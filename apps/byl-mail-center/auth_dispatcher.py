"""Single owned authentication dispatcher. No provider traffic unless explicitly enabled."""
import threading

class AuthDispatcher:
    def __init__(self,jobs,guard,*,allow_network=False,imap_factory=None,smtp_factory=None):
        if not callable(guard):raise ValueError("runtime guard required")
        self.jobs,self.guard=jobs,guard
        self.options={"allow_network":allow_network,"imap_factory":imap_factory,"smtp_factory":smtp_factory}
        self.stopping=threading.Event()
        self.failed=threading.Event()
        self.thread=None

    def checked(self):
        if self.stopping.is_set():raise PermissionError("worker stopping")
        self.guard()

    def start(self):
        if self.thread is not None:raise RuntimeError("dispatcher already started")
        self.guard()
        # The caller holds the service's exclusive lifetime mutex.
        self.jobs.recover_after_exclusive_stop()
        self.thread=threading.Thread(target=self.loop,name="mail-auth",daemon=False)
        self.thread.start()

    def loop(self):
        try:
            while not self.stopping.is_set():
                self.checked()
                pending=self.jobs.next_queued()
                if pending:
                    self.jobs.run(*pending,guard=self.checked,**self.options)
                self.stopping.wait(.5)
        except Exception:
            if not self.stopping.is_set():self.failed.set()

    def healthy(self):
        return self.thread is not None and self.thread.is_alive() and not self.failed.is_set()

    def stop(self):
        self.stopping.set()
        if self.thread is not None:self.thread.join()
