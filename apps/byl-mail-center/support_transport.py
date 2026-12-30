"""Bounded, private Support SCM transport; no archive or mail operations."""
from contextlib import contextmanager
import errno
from http.server import HTTPServer
import socket
import ssl
import select
import time
import threading


class ArchiveBusy(BlockingIOError):
    """Only an actual byte-lock conflict, not ACL/guard/IO errors."""


@contextmanager
def guarded_archive_lease(path, guard):
    import msvcrt
    guard(path)
    with path.open("rb") as handle:
        try:
            msvcrt.locking(handle.fileno(), msvcrt.LK_NBLCK, 1)
        except OSError as exc:
            # Windows CRT EACCES denotes contention for LK_NBLCK on this
            # already-open, guarded file. Do not classify open/guard failures.
            if exc.errno in (errno.EACCES, errno.EAGAIN, errno.EDEADLK):
                raise ArchiveBusy("archive lease busy") from None
            raise
        try:
            yield
        finally:
            handle.seek(0)
            msvcrt.locking(handle.fileno(), msvcrt.LK_UNLCK, 1)


class BoundedSupportTls(HTTPServer):
    allow_reuse_address = False
    request_queue_size = 8
    max_workers = 4
    io_timeout = 8

    def __init__(self, handler, bind, port, peer, tls):
        self.peer, self.tls = peer, tls
        self.timeout = 0.5
        self._slots = threading.BoundedSemaphore(self.max_workers)
        self._lock = threading.Lock()
        self._workers = set()
        self._connections = {}
        self._closing = False
        self._stopping = threading.Event()
        super().__init__((bind, port), handler)

    def get_request(self):
        # Accept and peer-check only; TLS handshake never occupies accept loop.
        conn, remote = super().get_request()
        if remote[0] != self.peer:
            conn.close()
            raise OSError("peer not allowed")
        conn.settimeout(self.io_timeout)
        return conn, remote

    def process_request(self, request, client_address):
        if not self._slots.acquire(blocking=False):
            # No authenticated protocol at this point: never fabricate HTTP busy.
            self.shutdown_request(request)
            return
        with self._lock:
            if self._closing:
                self._slots.release()
                self.shutdown_request(request)
                return
            worker = threading.Thread(target=self._serve,
                                      args=(request, client_address),
                                      name="support-tls", daemon=False)
            self._workers.add(worker)
            self._connections[worker] = request
            try:
                worker.start()
            except BaseException:
                self._workers.discard(worker)
                self._connections.pop(worker, None)
                self._slots.release()
                self.shutdown_request(request)
                raise

    def _serve(self, request, client_address):
        worker = threading.current_thread()
        conn = request
        try:
            with self._lock:
                if self._closing:
                    return
                conn = self.tls.wrap_socket(request, server_side=True,
                                            do_handshake_on_connect=False)
                self._connections[worker] = conn
            self._handshake(conn)
            self.finish_request(conn, client_address)
        except OSError:
            pass
        except Exception:
            self.handle_error(conn, client_address)
        finally:
            try:
                self.shutdown_request(conn)
            finally:
                with self._lock:
                    self._connections.pop(worker, None)
                    self._workers.discard(worker)
                    self._slots.release()

    def _handshake(self, conn):
        # Windows may not wake SSL's blocking handshake on socket shutdown.
        # Poll nonblocking only during negotiation; keep the original total
        # eight second budget and regular handler I/O timeout afterward.
        conn.setblocking(False)
        deadline = time.monotonic() + self.io_timeout
        while not self._stopping.is_set():
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                raise TimeoutError('support TLS handshake timeout')
            try:
                conn.do_handshake()
                conn.settimeout(self.io_timeout)
                return
            except ssl.SSLWantReadError:
                select.select([conn], [], [], min(remaining, 0.1))
            except ssl.SSLWantWriteError:
                select.select([], [conn], [], min(remaining, 0.1))
        raise OSError('support transport stopping')

    def server_close(self):
        # SCM stops accepting before this; close pending socket I/O to wake
        # slow peers and join admitted workers. Never kill an active DB/task call.
        with self._lock:
            self._closing = True
            self._stopping.set()
            connections = list(self._connections.values())
            workers = list(self._workers)
        super().server_close()
        for conn in connections:
            try:
                conn.shutdown(socket.SHUT_RDWR)
            except OSError:
                pass
        for worker in workers:
            worker.join()
