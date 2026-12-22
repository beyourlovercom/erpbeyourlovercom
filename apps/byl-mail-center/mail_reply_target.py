"""Canonical single reply address. No raw header or provider diagnostics escape."""
from email import policy
from email.parser import BytesHeaderParser

def reply_target(message, validate_address):
    # Headerregistry rejects malformed addresses and duplicate headers. An explicit
    # invalid Reply-To must never silently fall back to From.
    source = "Reply-To" if message.get_all("Reply-To", []) else "From"
    try:
        headers = message.get_all(source, [])
        if not headers:
            return None, "reply_target_missing"
        if len(headers) != 1 or headers[0].defects:
            return None, "reply_target_ambiguous"
        if any(group.display_name for group in headers[0].groups):
            return None, "reply_target_ambiguous"
        addresses = headers[0].addresses
        if len(addresses) != 1:
            return None, "reply_target_ambiguous"
        return validate_address(addresses[0].addr_spec), None
    except (AttributeError, ValueError, TypeError, UnicodeError):
        return None, "reply_target_invalid"

def detail_reply_target(raw, validate_address):
    try:
        message = BytesHeaderParser(policy=policy.default).parsebytes(raw)
        target, reason = reply_target(message, validate_address)
    except (ValueError, TypeError, UnicodeError):
        target, reason = None, "reply_target_invalid"
    return {"reply_target": target, "reply_target_error": reason}
