"""Exact post-1384 source-only overlay; never run against installed directory."""
from pathlib import Path
import argparse
from apply_vita_source_quote_overlay import patch,sha

ORIGINAL=("516ff1274fa6b7b3f6352c462625b7d8aec9b416f01433f6a5974a56693be6e1","44d8a2550456424c7822b47acbbd8c38c59e5a5a57a0afb5d672af99989be360")
ARCHIVE=("b3f568e130fe7cce5778bb3badda6a049b1e13e00531c145db67dbb32d339ffa","1311555b913ba446a775e412fba61aa49d7f4ee3bdf0af7ce2aadbd7451ab69f")
def apply(stage):
    stage=stage.resolve()
    if "stage" not in stage.name.lower():raise ValueError("isolated stage required")
    files={n:stage/n for n in ("vita_send.py","worker/vita_worker.py","vita_scm.py")}
    if (sha(files["vita_send.py"]),sha(files["worker/vita_worker.py"])) not in (ORIGINAL,ARCHIVE):raise ValueError("unexpected exact pair")
    if sha(files["vita_scm.py"])!="e242c06620d3dc27d0bf90cda72666a3a3d2a3f7af4b1123d2ff3d2bcbdf3d39":raise ValueError("unexpected SCM")
    out={}
    out["vita_send.py"]=patch(files["vita_send.py"],[
        ("        self.source_quote_enabled=source_quote_enabled is True","        self._source_quote_gate=source_quote_enabled"),
        ("    @contextmanager\n    def tx(self", "    @property\n    def source_quote_enabled(self):\n        try:return self._source_quote_gate() is True if callable(self._source_quote_gate) else self._source_quote_gate is True\n        except Exception:return False\n\n    @contextmanager\n    def tx(self"),
    ])
    for name in ("vita_scm.py","worker/vita_worker.py"):
        path=files[name]
        indent="    " if name=="vita_scm.py" else "            "
        out[name]=patch(path,[
            ("from vita_send import Outbox", "from vita_quote_deadline import enabled as quote_lease_enabled\nfrom vita_send import Outbox"),
            (indent+'quote_enabled=(ROOT/"source-quote-on").is_file()\n'+indent+'if quote_enabled:guarded(ROOT/"source-quote-on","readonly")',
             indent+'quote_enabled=lambda:quote_lease_enabled(ROOT/"source-quote-on",guarded)'),
        ])
    for name,raw in out.items():files[name].write_bytes(raw)
if __name__=="__main__":
    p=argparse.ArgumentParser();p.add_argument("stage",type=Path);apply(p.parse_args().stage)
