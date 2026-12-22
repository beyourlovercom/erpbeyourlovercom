"""Stable outbox failure codes only; never serialize provider text or mail content."""
import smtplib

REASONS = frozenset({
    "reply_target_missing","reply_target_ambiguous","reply_target_invalid","reply_target_changed",
    "reply_source_denied","reply_parent_missing","reply_parent_invalid","sender_credentials_unavailable",
    "sender_identity_invalid","recipient_not_authorized","authorization_denied","message_invalid",
    "queue_expired","interrupted","smtp_connect","smtp_helo","smtp_login","smtp_mail","smtp_rcpt","smtp_data",
})

class SendFailure(ValueError):
    def __init__(self, reason):
        if reason not in REASONS:raise ValueError("unknown failure reason")
        self.reason=reason
        super().__init__(reason)

def safe_code(code):
    return code if type(code) is int and 400<=code<=599 else None

def safe_outcome(connection,job,state):
    if state not in ("failed","uncertain"):return {}
    # Old queue databases are readable before the exclusive worker installs
    # the separate additive diagnostics table. Old failures remain unclassified.
    if not connection.execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name='send_failure'").fetchone():return {}
    row=connection.execute("SELECT reason,smtp_code FROM send_failure WHERE job=?",(job,)).fetchone()
    if not row or row[0] not in REASONS:return {}
    return {"failure_reason":row[0],"smtp_code":safe_code(row[1])}

def smtp_outcome(guard,login,sender,creds,recipients,raw,factory,host,port,tls_context):
    client=None
    data_started=False
    stage="smtp_connect"
    try:
        guard()
        client=(factory or smtplib.SMTP_SSL)(host,port,timeout=10,context=tls_context())
        stage="smtp_helo"
        client.ehlo_or_helo_if_needed()
        stage="smtp_login"
        guard()
        client.login(login,creds["password"])
        stage="smtp_mail"
        guard()
        code,_=client.mail(sender)
        if code!=250:return "failed",stage,safe_code(code)
        stage="smtp_rcpt"
        for recipient in recipients:
            guard()
            code,_=client.rcpt(recipient)
            if code not in (250,251,252):return "failed",stage,safe_code(code)
        stage="smtp_data"
        guard()
        data_started=True
        code,_=client.data(raw)
        if code==250:return "accepted",None,None
        return ("failed" if safe_code(code) else "uncertain"),stage,safe_code(code)
    except smtplib.SMTPResponseException as exc:
        code=safe_code(exc.smtp_code)
        return ("failed" if code or not data_started else "uncertain"),stage,code
    except PermissionError:
        return ("uncertain" if data_started else "failed"),"authorization_denied",None
    except (OSError,smtplib.SMTPException):
        return ("uncertain" if data_started else "failed"),stage,None
    finally:
        if client is not None:
            try:client.close()
            except Exception:pass
