"""Read only canonical Support identity literals; never import the web service.

The incremental writer has its own reviewed protocol implementation. Importing
the reader module merely for constants couples two separate runtime module graphs.
The scheduled launcher's existing private import path remains authoritative.
"""
import ast
import hashlib
from importlib.util import find_spec
from pathlib import Path
import re

def _entropy(value):
    # Legacy writer deployment uses hashlib.sha256(b"literal label").digest().
    # Reproduce only this pure expression without evaluating source code.
    if isinstance(value, ast.Call):
        if (not isinstance(value.func, ast.Attribute) or value.func.attr != "digest"
                or value.args or value.keywords or not isinstance(value.func.value, ast.Call)):
            raise RuntimeError("invalid Support entropy expression")
        inner = value.func.value
        if (not isinstance(inner.func, ast.Attribute) or inner.func.attr != "sha256"
                or not isinstance(inner.func.value, ast.Name) or inner.func.value.id != "hashlib"
                or len(inner.args) != 1 or inner.keywords):
            raise RuntimeError("invalid Support entropy digest")
        raw = ast.literal_eval(inner.args[0])
        if not isinstance(raw, bytes) or not 1 <= len(raw) <= 128:
            raise RuntimeError("invalid Support entropy label")
        return hashlib.sha256(raw).digest()
    return ast.literal_eval(value)


_NAMES = frozenset(("ARCHIVE", "ENTROPY", "MAILBOX"))


def load_identity(source=None):
    if source is None:
        spec = find_spec("support_read_sidecar")
        if spec is None or not spec.origin or spec.submodule_search_locations is not None:
            raise RuntimeError("Support identity source unavailable")
        source = Path(spec.origin)
    source = Path(source)
    if source.name != "support_read_sidecar.py" or not source.is_file() or source.stat().st_size > 65536:
        raise RuntimeError("invalid Support identity source")
    tree = ast.parse(source.read_text(encoding="utf-8-sig"), filename=str(source))
    values = {}
    for node in tree.body:
        if not isinstance(node, ast.Assign):
            continue
        names = [target.id for target in node.targets if isinstance(target, ast.Name) and target.id in _NAMES]
        if not names:
            continue
        if len(node.targets) != 1 or len(names) != 1 or names[0] in values:
            raise RuntimeError("ambiguous Support identity")
        name = names[0]
        value = node.value
        if name == "ARCHIVE":
            if (not isinstance(value, ast.Call) or not isinstance(value.func, ast.Name)
                    or value.func.id != "Path" or len(value.args) != 1 or value.keywords):
                raise RuntimeError("invalid Support archive literal")
            value = value.args[0]
        try:
            values[name] = _entropy(value) if name == 'ENTROPY' else ast.literal_eval(value)
        except (ValueError, TypeError, SyntaxError):
            raise RuntimeError("nonliteral Support identity") from None
    if set(values) != _NAMES:
        raise RuntimeError("incomplete Support identity")
    raw = values["ARCHIVE"]
    entropy = values["ENTROPY"]
    mailbox = values["MAILBOX"]
    if (not isinstance(raw, str) or not Path(raw).is_absolute() or ".." in Path(raw).parts
            or not isinstance(entropy, bytes) or not 1 <= len(entropy) <= 128
            or not isinstance(mailbox, str) or not re.fullmatch(r"[a-f0-9]{32}", mailbox)):
        raise RuntimeError("invalid Support identity")
    return Path(raw), entropy, mailbox
