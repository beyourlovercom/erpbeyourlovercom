"""Single-operator disabled mailbox activation pilot; no provider networking."""
import json,re
from service_api import Service
from protocols import address
from mail_store import canonical

ACTOR=re.compile(r"erp-[1-9][0-9]{0,18}")
MAILBOX=re.compile(r"/v1/mailboxes/([a-f0-9]{32})/(settings|test)")

def validate_scope(actor,approved):
    if not isinstance(actor,str) or not ACTOR.fullmatch(actor):
        raise ValueError("one explicit ERP operator required")
    return actor,address(approved).casefold()

class ActivationSettings(Service):
    def __init__(self,store,sign,actor,approved,**kw):
        self.operator,self.approved=validate_scope(actor,approved)
        super().__init__(store,sign,admins=(),settings_only=True,**kw)

    def verify(self,method,path,headers,body):
        actor=super().verify(method,path,headers,body)
        if method=="GET" and path=="/v1/health":
            if actor in (self.operator,"erp-health-uat"):return actor
            raise PermissionError("actor outside pilot")
        if actor!=self.operator:
            raise PermissionError("actor outside pilot")
        if method=="GET" and path=="/v1/settings":return actor
        if method=="POST" and path=="/v1/settings/provision":
            try:data=json.loads(body)
            except Exception:raise PermissionError("pilot request denied") from None
            if (not isinstance(data,dict) or not isinstance(data.get("address"),str)
                or data["address"].casefold()!=self.approved or data.get("kind")!="personal"
                or type(data.get("sync_days")) is not int or data["sync_days"]!=30):
                raise PermissionError("pilot mailbox scope")
            return actor
        match=MAILBOX.fullmatch(path)
        if method=="POST" and match:
            mid,action=match.groups()
            with self.store.tx() as c:
                row=c.execute("SELECT kind,config,enabled FROM mailbox WHERE id=?",(mid,)).fetchone()
                if not row or row[0]!="personal" or row[2] or not row[1]:
                    raise PermissionError("disabled personal mailbox required")
                self.store.require(c,actor,mid,"can_manage")
                data=json.loads(self.store.open(row[1],"config",mid))
                if data.get("address","").casefold()!=self.approved:
                    raise PermissionError("pilot mailbox scope")
            if action=="settings":
                try:days=json.loads(body).get("days")
                except Exception:raise PermissionError("pilot request denied") from None
                if type(days) is not int or days!=30:raise PermissionError("pilot sync scope")
            return actor
        raise PermissionError("operation outside pilot")

    def request(self,method,path,headers,body):
        status,payload=super().request(method,path,headers,body)
        if status==200 and method=="GET" and path=="/v1/settings":
            payload={"admin":False,"shared":[],"mailboxes":[m for m in payload.get("mailboxes",[])
                if m.get("kind")=="personal" and m.get("address","").casefold()==self.approved
                and m.get("enabled") is False]}
        return status,payload
