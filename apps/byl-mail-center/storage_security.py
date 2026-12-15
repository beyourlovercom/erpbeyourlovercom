"""Strict local NTFS ACL verification for the Mail Center settings pilot."""
import os
import stat
from pathlib import Path

SYSTEM = "S-1-5-18"
ADMINS = "S-1-5-32-544"

def assert_private(path):
    path = Path(path)
    st = path.lstat()
    if stat.S_ISLNK(st.st_mode) or getattr(st,"st_file_attributes",0) & 0x400:
        raise ValueError("reparse point rejected")
    if os.name != "nt":
        if st.st_mode & 0o077:
            raise ValueError("private path required")
        return
    import win32api, win32con, win32security
    token = win32security.OpenProcessToken(win32api.GetCurrentProcess(),win32con.TOKEN_QUERY)
    try:
        current = win32security.ConvertSidToStringSid(win32security.GetTokenInformation(token,win32security.TokenUser)[0])
    finally:
        token.Close()
    trusted = {SYSTEM, ADMINS, current}
    sd = win32security.GetNamedSecurityInfo(str(path),win32security.SE_FILE_OBJECT,
        win32security.OWNER_SECURITY_INFORMATION | win32security.DACL_SECURITY_INFORMATION)
    owner = win32security.ConvertSidToStringSid(sd.GetSecurityDescriptorOwner())
    acl = sd.GetSecurityDescriptorDacl()
    if owner not in trusted or acl is None or acl.GetAceCount()==0:
        raise ValueError("private owner and explicit DACL required")
    for n in range(acl.GetAceCount()):
        ace = acl.GetAce(n)
        if len(ace)!=3 or ace[0][0] != win32security.ACCESS_ALLOWED_ACE_TYPE:
            raise ValueError("unsupported ACL entry")
        if win32security.ConvertSidToStringSid(ace[2]) not in trusted | {"S-1-3-4"}:
            raise ValueError("unexpected ACL trustee")
