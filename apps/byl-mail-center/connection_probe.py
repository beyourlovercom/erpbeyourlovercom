"""Explicit one-account provider authentication, no mailbox reads or send commands."""
import imaplib
import smtplib
from protocols import IMAP_HOST, IMAP_PORT, SMTP_HOST, SMTP_PORT, tls_context, TIMEOUT, address

def check_auth(credentials, imap_factory=None, smtp_factory=None, allow_network=False, guard=None):
    if (imap_factory is None or smtp_factory is None) and not allow_network:
        raise PermissionError("live authentication disabled")
    address(credentials["address"])
    guard=guard or (lambda:None)
    imap_factory = imap_factory or imaplib.IMAP4_SSL
    smtp_factory = smtp_factory or smtplib.SMTP_SSL
    result = {"imap":"failed","smtp":"failed"}
    client=None
    try:
        guard()
        client=imap_factory(IMAP_HOST,IMAP_PORT,ssl_context=tls_context(),timeout=TIMEOUT)
        guard()
        status,_=client.login(credentials["address"],credentials["password"])
        if status=="OK":
            result["imap"]="authenticated"
    except (OSError,imaplib.IMAP4.error):
        pass
    finally:
        if client is not None:
            try: client.logout()
            except Exception: pass
    client=None
    try:
        guard()
        client=smtp_factory(SMTP_HOST,SMTP_PORT,context=tls_context(),timeout=TIMEOUT)
        client.ehlo_or_helo_if_needed()
        guard()
        code,_=client.login(credentials["address"],credentials["password"])
        if code==235:
            result["smtp"]="authenticated"
    except (OSError,smtplib.SMTPException):
        pass
    finally:
        if client is not None:
            try: client.close()
            except Exception: pass
    return {"ok":all(x=="authenticated" for x in result.values()),**result}

def scoped_probe(store, approved_address, imap_factory=None, smtp_factory=None, allow_network=False):
    approved_address=address(approved_address).casefold()
    if (imap_factory is None or smtp_factory is None) and not allow_network:
        raise PermissionError("live authentication disabled")
    def probe(actor,mailbox,admin):
        with store.tx() as c:
            row=c.execute("SELECT kind,config,enabled FROM mailbox WHERE id=?",(mailbox,)).fetchone()
            if not row or not row[1] or row[2]:
                raise PermissionError("disabled test mailbox required")
            if row[0]=="personal":
                store.require(c,actor,mailbox,"can_manage")
            elif not admin:
                raise PermissionError("administrator required")
            import json
            credentials=json.loads(store.open(row[1],"config",mailbox))
            if credentials["address"].casefold()!=approved_address:
                raise PermissionError("not the approved test mailbox")
        result=check_auth(credentials,imap_factory,smtp_factory,allow_network)
        with store.tx() as c:
            store.audit(c,actor,mailbox,"auth_probe_pass" if result["ok"] else "auth_probe_failed",mailbox)
        return result
    return probe
