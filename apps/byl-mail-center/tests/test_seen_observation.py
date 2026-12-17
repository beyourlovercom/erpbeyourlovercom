from datetime import date
from pathlib import Path
import tempfile
import unittest

from mailbox_workspace import folder_page
from mail_store import Store
from protocols import observed_seen, sync_folder
from test_protocols import FakeIMAP, mail


class FlagIMAP(FakeIMAP):
    def uid(self, command, *args):
        if command == "FETCH" and args[1] == "(UID RFC822.SIZE FLAGS)":
            self.calls.append((command, args))
            uid = int(args[0])
            flags = {1: b" FLAGS (\\Seen)", 2: b" FLAGS ()", 3:b""}[uid]
            return "OK", [b"1 (UID %d RFC822.SIZE %d%s)" % (uid, len(self.messages[uid]), flags)]
        return super().uid(command, *args)


class SeenTest(unittest.TestCase):
    def test_unknown_and_conflicting_metadata_is_not_unread(self):
        for rows in ([b"1 (UID 8 FLAGS ())"], [b"1 (UID 7)"],
                     [b"1 (UID 7 FLAGS (a) FLAGS (b))"], [b"1 (UID 7 FLAGS ())", b"2 (UID 99 FLAGS (\\Seen))"]):
            self.assertIsNone(observed_seen(rows, 7))
        self.assertTrue(observed_seen([b"1 (UID 7 FLAGS (\\Seen \\Answered))"], 7))
        self.assertFalse(observed_seen([b"1 (UID 7 FLAGS ())"], 7))

    def test_folder_and_detail_use_observed_uid_and_ignore_previous_epoch(self):
        with tempfile.TemporaryDirectory() as tmp:
            store=Store(Path(tmp),b'x'*32)
            actor='erp-3'
            mb=store.provision(actor,'fixture@example.test','fixture','personal',30)
            with store.tx() as c:
                c.execute("UPDATE mailbox SET enabled=1 WHERE id=?",(mb,))
            provider=FlagIMAP({i:mail(mid=f"<{i}@example.test>") for i in range(1,4)})
            sync_folder(store,mb,since=date(2026,12,1),factory=provider,observe_seen=True)
            by_uid={r["uid"]:r for r in folder_page(store,actor,mb,"inbox")["items"]}
            self.assertEqual(len(by_uid),3)
            self.assertIs(by_uid[1]["unread"],False)
            self.assertIs(by_uid[2]["unread"],True)
            self.assertNotIn("unread",by_uid[3])
            self.assertEqual(store.inbox_seen_observation(actor,mb,by_uid[2]["id"])["unread"],True)
            provider2=FakeIMAP({2:provider.messages[2]},epoch=2)
            sync_folder(store,mb,since=date(2026,12,1),factory=provider2)
            self.assertNotIn("unread",folder_page(store,actor,mb,"inbox")["items"][0])
            self.assertEqual(store.inbox_seen_observation(actor,mb,by_uid[2]["id"]),{})
            self.assertTrue(all(cmd in ("SEARCH","FETCH") for cmd,_ in provider.calls+provider2.calls))
