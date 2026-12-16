"""Bounded streaming implementation of the existing BYL-MC-BACKUP-1 AES-GCM format."""
from contextlib import contextmanager
import os
import tempfile
import zipfile

from cryptography.hazmat.primitives.ciphers import Cipher, algorithms, modes

MAGIC = b"BYL-MC-BACKUP-1"
MAX_BACKUP = 2 * 1024**3
MAX_FILES = 50000
BLOCK = 1024**2


def transform(source, target, context, length):
    context.authenticate_additional_data(MAGIC)
    while length:
        block = source.read(min(BLOCK, length))
        if not block:
            raise ValueError("truncated archive")
        length -= len(block)
        target.write(context.update(block))
    target.write(context.finalize())


def encrypt_archive(contents, key, output):
    if len(contents) > MAX_FILES:
        raise ValueError("too many files")
    with tempfile.TemporaryFile(dir=output.parent) as payload:
        with zipfile.ZipFile(payload, "w", compression=zipfile.ZIP_STORED) as archive:
            for name, path in contents:
                archive.write(path, name)
        size = payload.tell()
        if size > MAX_BACKUP:
            raise ValueError("archive too large")
        payload.seek(0)
        nonce = os.urandom(12)
        enc = Cipher(algorithms.AES(key), modes.GCM(nonce)).encryptor()
        with output.open("xb") as out:
            out.write(MAGIC + nonce)
            transform(payload, out, enc, size)
            out.write(enc.tag)
            out.flush()
            os.fsync(out.fileno())


@contextmanager
def verified_archive(source, key, private_stage):
    with source.open("rb") as inp, tempfile.TemporaryFile(dir=private_stage) as payload:
        size = os.fstat(inp.fileno()).st_size - len(MAGIC) - 28
        if not 0 < size <= MAX_BACKUP or inp.read(len(MAGIC)) != MAGIC:
            raise ValueError("invalid archive")
        nonce = inp.read(12)
        inp.seek(-16, 2)
        tag = inp.read(16)
        inp.seek(len(MAGIC)+12)
        dec = Cipher(algorithms.AES(key), modes.GCM(nonce, tag)).decryptor()
        transform(inp, payload, dec, size)
        # No ZIP parsing or restore writes until the entire tag has verified.
        payload.seek(0)
        with zipfile.ZipFile(payload) as archive:
            yield archive
