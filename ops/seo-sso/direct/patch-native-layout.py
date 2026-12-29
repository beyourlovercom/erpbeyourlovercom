"""Build an isolated native layout candidate; never edit the input layout."""
from pathlib import Path
import sys

PATHS = {
    "SP_WEBPATH": ["/css/bootstrap.min.css", "/jquery-ui/jquery-ui.min.css",
        "/css/fontawesome/css/all.min.css", "/css/simplemde.min.css", "/jquery-ui/jquery-ui.min.js"],
    "SP_CSSPATH": ["/datepicker.css", "/screen.css", "/screen_rtl.css", "/andy-native.css"],
    "SP_JSPATH": ["/jquery-3.3.1.min.js", "/popper.min.js", "/bootstrap.min.js",
        "/datepicker.js", "/loader.js", "/jquery.tablesorter.min.js", "/simplemde.min.js",
        "/tinymce/tinymce.min.js", "/common.js", "/popup.js"],
    "SP_THEME_WEB_PATH": ["/js/andy-native.js"],
}
PREFIX = {"SP_WEBPATH": "", "SP_CSSPATH": "/themes/andy/css",
          "SP_JSPATH": "/js", "SP_THEME_WEB_PATH": "/themes/andy"}

def patch(source):
    for constant, paths in PATHS.items():
        for path in paths:
            prefix = '<?php echo '+constant
            candidates=[prefix+'?>'+path,prefix+'; ?>'+path]
            suffixes=['?<?php echo $spKey?>','?v1.2.0']
            matches=[c+s for c in candidates for s in suffixes if c+s in source]
            if len(matches)!=1 or source.count(matches[0])!=1:
                raise ValueError("Unexpected native layout asset: "+constant+path)
            url=matches[0].split('?<?php echo $spKey?>')[0].split('?v1.2.0')[0]
            asset=PREFIX[constant]+path
            query='<?php $andyAssetHash = @hash_file("sha256", SP_ABSPATH . "'+asset+'"); echo $andyAssetHash ? "av=".$andyAssetHash : $spKey; ?>'
            source=source.replace(matches[0],url+"?"+query)
    old='<link rel="manifest" href="<?php echo SP_WEBPATH?>/manifest.json" />'
    if source.count(old)!=1:
        raise ValueError("Unexpected manifest declaration")
    return source.replace(old,'<link rel="manifest" href="<?php echo SP_WEBPATH?>/manifest.json" crossorigin="use-credentials" />')

if __name__=="__main__":
    if len(sys.argv)!=3: raise SystemExit("usage: patch-native-layout.py INPUT OUTPUT")
    src,dst=map(Path,sys.argv[1:])
    if src.resolve()==dst.resolve() or dst.exists(): raise SystemExit("output must be new isolated file")
    with src.open("r",encoding="utf-8",newline="") as f: data=f.read()
    with dst.open("x",encoding="utf-8",newline="") as f: f.write(patch(data))
