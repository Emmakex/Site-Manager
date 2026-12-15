#!/usr/bin/env python3
"""Read-only release parity and next-version plan. Never commits to SVN."""
import argparse
import hashlib
import json
import pathlib
import re
import stat
import subprocess
import tempfile
import urllib.request
import xml.etree.ElementTree as ET
import zipfile

CONFIG = {
    "kairoseth-ai-transparency": ("ai-transparency.php", "KAIROSETH_AI_TRANSPARENCY_VERSION"),
    "emmake-site-manager": ("emmake-site-manager.php", "EMMAKE_SM_VERSION"),
}
DOC_EXCEPTION = ("emmake-site-manager", "1.0.2",
    "d6c71e06a614a7f5f1b63a1c08a005b5e242db4efc12e9efc7d7904d7fb69fa2",
    "0a9ca612c80cf27e148d571ae5758efbf26a90636a1180c11b96e641dcd95eb1",
    "6c4977841c0512cee04edd4ac02654f9b9e80e0d197b45d91490188ffe4057eb")

def require(ok, message):
    if not ok:
        raise ValueError(message)

def sha(data):
    return hashlib.sha256(data).hexdigest()

def version_key(v):
    require(re.fullmatch(r"(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)", v), "Invalid stable version: "+v)
    return tuple(map(int, v.split(".")))

def zip_files(path, slug):
    result = {}
    seen = set()
    with zipfile.ZipFile(path) as z:
        require(len(z.infolist()) <= 5000 and sum(i.file_size for i in z.infolist()) <= 100*1024*1024, "ZIP limits exceeded")
        for i in z.infolist():
            name = i.filename.rstrip("/")
            parts = name.split("/")
            require(parts[0] == slug and all(p not in ("", ".", "..", ".svn", ".git") for p in parts)
                    and "\\" not in name and not any(ord(c)<32 for c in name), "Invalid ZIP path: "+name)
            require(name.casefold() not in seen, "Duplicate or case-colliding ZIP entry: "+name)
            seen.add(name.casefold())
            mode = stat.S_IFMT(i.external_attr >> 16)
            require(mode in (0, stat.S_IFREG, stat.S_IFDIR), "Nonregular ZIP entry: "+name)
            if not i.is_dir():
                require(len(parts)>1 and mode != stat.S_IFDIR, "Invalid file entry")
                result["/".join(parts[1:])] = z.read(i)
    require(result, "Empty ZIP")
    return result

def tree_files(path):
    result = {}
    for p in path.rglob("*"):
        require(not p.is_symlink(), "Unexpected symlink: "+str(p))
        if p.is_file():
            result[p.relative_to(path).as_posix()] = p.read_bytes()
    return result

def match_one(pattern, content, field):
    values = re.findall(pattern, content, re.M)
    require(len(values)==1, "Missing or ambiguous "+field)
    return values[0]

def metadata(files, slug):
    main, constant = CONFIG[slug]
    php = files[main].decode("utf-8-sig")
    readme = files["readme.txt"].decode("utf-8-sig")
    header = match_one(r"^[ \t]*\*[ \t]*Version:[ \t]*([^\s]+)[ \t]*\r?$", php, "Version")
    runtime = match_one(r"""define\s*\(\s*['"]"""+constant+r"""['"]\s*,\s*['"]([^'"]+)['"]\s*\)""", php, "runtime constant")
    stable = match_one(r"^Stable tag:[ \t]*([^\s]+)[ \t]*\r?$", readme, "Stable tag")
    domain = match_one(r"^[ \t]*\*[ \t]*Text Domain:[ \t]*([^\s]+)[ \t]*\r?$", php, "Text Domain")
    require(domain==slug, "Wrong distribution text domain: "+domain)
    return header, runtime, stable

def manifest(files):
    return {k:sha(v) for k,v in sorted(files.items())}

def diff(expected, actual):
    return {"missing":sorted(expected.keys()-actual.keys()),
            "extra":sorted(actual.keys()-expected.keys()),
            "changed":sorted(k for k in expected.keys()&actual.keys() if expected[k]!=actual[k])}

def equal(expected, actual, label):
    d=diff(expected,actual)
    require(not any(d.values()), label+" mismatch: "+json.dumps(d))
    print(label+": EXACT_MANIFEST_MATCH")

def run_svn(*args):
    return subprocess.check_output(["svn",*args,"--non-interactive","--no-auth-cache"], timeout=180)

def export(url, path):
    run_svn("export","--ignore-externals",url,str(path))
    return tree_files(path)

def self_test():
    for slug,(main,constant) in CONFIG.items():
        php=(" * Version: 1.2.3\n * Text Domain: "+slug+"\ndefine('"+constant+"', '1.2.3');").encode()
        files={main:php,"readme.txt":b"Stable tag: 1.2.3\n","assets/admin.css":b"test"}
        require(metadata(files,slug)==("1.2.3",)*3,"Metadata self-test")
        old=dict(files);old[main]=php.replace(b"1.2.3",b"1.2.2")
        require(metadata(old,slug)!=("1.2.3",)*3,"Stale header not detected")
        require(diff(manifest(files),manifest(old))["changed"]==[main],"Manifest mismatch not detected")
        css=dict(files);css["assets/admin.css"]=b"old"
        require(diff(manifest(files),manifest(css))["changed"]==["assets/admin.css"],"CSS drift not detected")
        with tempfile.TemporaryDirectory() as d:
            p=pathlib.Path(d)/"test.zip"
            with zipfile.ZipFile(p,"w") as z:
                for k,v in files.items(): z.writestr(slug+"/"+k,v)
            require(zip_files(p,slug)==files,"ZIP roundtrip")
            with zipfile.ZipFile(p,"a") as z: z.writestr(slug+"/../bad",b"x")
            try: zip_files(p,slug)
            except ValueError: pass
            else: raise ValueError("Unsafe ZIP accepted")
    print("RELEASE_GUARD_SELF_TEST_OK")

def main():
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument("--self-test",action="store_true")
    p.add_argument("--slug",choices=CONFIG)
    p.add_argument("--version")
    p.add_argument("--zip",type=pathlib.Path)
    p.add_argument("--sha256")
    p.add_argument("--mode",choices=("audit","plan"),default="audit")
    p.add_argument("--report",type=pathlib.Path)
    a=p.parse_args()
    if a.self_test:
        self_test()
        return
    require(all((a.slug,a.version,a.zip,a.sha256,a.report)),"Missing release parameters")
    version_key(a.version)
    require(re.fullmatch(r"[a-f0-9]{64}",a.sha256),"Invalid SHA-256")
    require(sha(a.zip.read_bytes())==a.sha256,"Release ZIP SHA-256 mismatch")
    files=zip_files(a.zip,a.slug)
    require(metadata(files,a.slug)==(a.version,)*3,"Approved ZIP metadata mismatch")
    expected=manifest(files)
    root="https://plugins.svn.wordpress.org/"+a.slug
    report={"slug":a.slug,"version":a.version,"mode":a.mode,"source_sha256":a.sha256,"file_count":len(files)}
    with tempfile.TemporaryDirectory() as d:
        tmp=pathlib.Path(d)
        trunk=export(root+"/trunk",tmp/"trunk")
        current=metadata(trunk,a.slug)
        report["trunk_metadata"]=current
        if a.mode=="plan":
            require(current[0]==current[1]==current[2],"Existing trunk metadata inconsistent")
            require(version_key(a.version)>version_key(current[2]),"New release must exceed current stable version")
            tags=ET.fromstring(run_svn("ls","--xml",root+"/tags"))
            require(a.version not in [e.findtext("name") for e in tags.findall(".//entry")],"Existing tag: immutable")
            stable=export(root+"/tags/"+current[2],tmp/"current")
            require(metadata(stable,a.slug)==(current[2],)*3,"Current stable tag inconsistent")
            report["trunk_diff"]=diff(expected,manifest(trunk))
            report["new_tag"]=a.version
            print("NEXT_RELEASE_PLAN_VERIFIED_NO_SVN_WRITES")
        else:
            require(current==(a.version,)*3,"Trunk metadata mismatch")
            # Only the exact previously authorized captions-only change is allowed.
            if (a.slug,a.version,a.sha256,expected.get("readme.txt"))==DOC_EXCEPTION[:4]:
                expected["readme.txt"]=DOC_EXCEPTION[4]
                report["approved_documentation_exception"]="SVN r3870187 captions-only readme"
            tag=export(root+"/tags/"+a.version,tmp/"tag")
            require(metadata(tag,a.slug)==(a.version,)*3,"SVN tag metadata mismatch")
            equal(expected,manifest(trunk),"SVN trunk")
            equal(expected,manifest(tag),"SVN tag")
            url="https://downloads.wordpress.org/plugin/"+a.slug+"."+a.version+".zip"
            public=tmp/"public.zip"
            with urllib.request.urlopen(url,timeout=60) as response:
                data=response.read(110*1024*1024+1)
            require(len(data)<=110*1024*1024,"Public ZIP too large")
            public.write_bytes(data)
            public_files=zip_files(public,a.slug)
            require(metadata(public_files,a.slug)==(a.version,)*3,"Public ZIP metadata mismatch")
            equal(expected,manifest(public_files),"WordPress.org public ZIP")
            report["public_zip_sha256"]=sha(data)
            print("PUBLIC_RELEASE_PARITY_VERIFIED")
    report["expected_manifest"]=expected
    a.report.parent.mkdir(parents=True,exist_ok=True)
    a.report.write_text(json.dumps(report,indent=2,sort_keys=True)+"\n")
    print(json.dumps({k:v for k,v in report.items() if k!="expected_manifest"},indent=2))
if __name__=="__main__":
    main()
