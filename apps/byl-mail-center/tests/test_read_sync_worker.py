import unittest
from unittest.mock import patch
from test_read_state_sync import Store, Fake, M, MID
from read_sync_worker import run_read_intents

OP="00000000-0000-4000-8000-000000000001"
LEASE="00000000-0000-4000-8000-000000000002"
def intent(**kw):
    return dict({"mailbox":M,"message":MID,"operation_id":OP,"generation":1,"lease_id":LEASE,
                 "desired":True,"historical":False},**kw)
class Client(Fake):
    def __enter__(self):return self
    def __exit__(self,*a):return False
    def login(self,*a):return "OK",[b"ok"]
class WorkerTest(unittest.TestCase):
    def setUp(self):
        self.store=Store(); self.store.worker_credentials=lambda mailbox:{"address":"fixture@example.test","password":"fixture"}
        self.guard=lambda:None
    def run_worker(self,c,items,lose=False):
        receipts=[]
        def exchange(action,packet):
            if action=="claim":return {"items":items}
            receipts.append(packet)
            if lose:raise TimeoutError("simulated lost receipt")
            return {"accepted":True}
        with patch("read_sync_worker.check_archive",lambda *a:None):
            result=run_read_intents(self.store,M,"erp-18",self.guard,exchange,factory=lambda *a,**k:c)
        return result,receipts
    def test_exact_read_success(self):
        c=Client();n,rs=self.run_worker(c,[intent()]);self.assertEqual(n,1);self.assertEqual(rs[0]["status"],"verified")
        self.assertTrue(rs[0]["seen"]);self.assertEqual(rs[0]["uid"],12)
    def test_lost_receipt_no_second_store(self):
        c=Client()
        with self.assertRaises(TimeoutError):self.run_worker(c,[intent()],lose=True)
        self.run_worker(c,[intent(lease_id="00000000-0000-4000-8000-000000000003")])
        self.assertEqual(sum(x[0]=="STORE" for x in c.calls),1)
    def test_wrong_original_blocks(self):
        c=Client(raw=b"wrong");_,rs=self.run_worker(c,[intent()]);self.assertEqual(rs[0]["status"],"conflict")
        self.assertFalse(any(x[0]=="STORE" for x in c.calls))
    def test_unverified_provider_response_unknown(self):
        c=Client(store_works=False);_,rs=self.run_worker(c,[intent()]);self.assertEqual(rs[0]["status"],"unknown")
    def test_historical_unread_never_runs(self):
        c=Client(seen=True)
        with self.assertRaises(ValueError):self.run_worker(c,[intent(desired=False,historical=True)])
        self.assertEqual(c.calls,[])
    def test_external_observation_never_stores(self):
        c=Client(seen=True);seen=[]
        def exchange(action,packet):
            if action=="claim":return {"items":[],"observe":[{"message":MID,"generation":0,"operation_id":None}]}
            seen.append((action,packet));return {"accepted":True}
        with patch("read_sync_worker.check_archive",lambda *a:None):
            self.assertEqual(run_read_intents(self.store,M,"erp-18",self.guard,exchange,factory=lambda *a,**k:c),0)
        self.assertEqual(seen[0][0],"observe");self.assertTrue(seen[0][1]["seen"]);self.assertFalse(any(x[0]=="STORE" for x in c.calls))
    def test_unknown_item_does_not_stop_remaining_independent_intents(self):
        c=Client()
        second=intent(message="c"*32,operation_id="00000000-0000-4000-8000-000000000003")
        with patch("read_sync_worker.apply",side_effect=[TimeoutError(),{"seen":True,"epoch":1,"uid":21}]):
            n,rows=self.run_worker(c,[intent(),second])
        self.assertEqual(n,2);self.assertEqual([r["status"] for r in rows],["unknown","verified"])
if __name__=="__main__":unittest.main()
