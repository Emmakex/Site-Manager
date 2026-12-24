#!/usr/bin/env python3
"""Resolve independent WordPress.org version from checked-in directory readme."""
import argparse
import pathlib
import re
import tempfile
import zipfile

VERSION = r"(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)"
ROOT = pathlib.Path(__file__).resolve().parents[1]
README = ROOT / "scripts/wordpress-directory-readme.txt"

def one(pattern, text, label):
    values = re.findall(pattern, text, re.M)
    if len(values) != 1:
        raise ValueError("Missing or ambiguous "+label)
    return values[0]

def resolve(text):
    v = one(r"^Stable tag:[ \t]*("+VERSION+r")[ \t]*\r?$",text,"Stable tag")
    match = re.search(r"^== Changelog ==\s*\n\s*= ("+VERSION+r") =[ \t]*\r?$",text,re.M)
    if not match or match.group(1)!=v:
        raise ValueError("Latest changelog version must match Stable tag")
    return v

def verify_zip(path, v):
    slug="emmake-site-manager"
    if path.name != slug+"-"+v+".zip":
        raise ValueError("Directory ZIP filename mismatch")
    with zipfile.ZipFile(path) as z:
        php=z.read(slug+"/"+slug+".php").decode("utf-8")
        readme=z.read(slug+"/readme.txt").decode("utf-8")
        header=one(r"^[ \t]*\*[ \t]*Version:[ \t]*("+VERSION+r")[ \t]*\r?$",php,"PHP Version")
        runtime=one(r"""define\s*\(\s*['"]EMMAKE_SM_VERSION['"]\s*,\s*['"]("""+VERSION+r""")['"]\s*\)""",php,"runtime version")
        domain=one(r"^[ \t]*\*[ \t]*Text Domain:[ \t]*([^\s]+)[ \t]*\r?$",php,"text domain")
        if (header,runtime,resolve(readme),domain)!=(v,v,v,slug):
            raise ValueError("Directory ZIP metadata mismatch")
    print("DIRECTORY_ZIP_VERSION_VERIFIED",v)

def self_test():
    for v in ("1.0.2","1.0.3","2.1.0"):
        text="Stable tag: "+v+"\n\n== Changelog ==\n\n= "+v+" =\n"
        assert resolve(text)==v
        for bad in (text.replace("= "+v+" =","= 0.0.1 ="),text+"Stable tag: "+v+"\n"):
            try:resolve(bad)
            except ValueError:pass
            else:raise AssertionError("Invalid metadata accepted")
        with tempfile.TemporaryDirectory() as d:
            p=pathlib.Path(d)/("emmake-site-manager-"+v+".zip")
            with zipfile.ZipFile(p,"w") as z:
                z.writestr("emmake-site-manager/readme.txt",text)
                z.writestr("emmake-site-manager/emmake-site-manager.php"," * Version: "+v+"\n * Text Domain: emmake-site-manager\ndefine('EMMAKE_SM_VERSION', '"+v+"');\n")
            verify_zip(p,v)
    print("DIRECTORY_VERSION_SELF_TEST_OK")

if __name__=="__main__":
    p=argparse.ArgumentParser()
    p.add_argument("--self-test",action="store_true")
    p.add_argument("--verify-zip",type=pathlib.Path)
    a=p.parse_args()
    if a.self_test:self_test()
    else:
        version=resolve(README.read_text(encoding="utf-8"))
        if a.verify_zip:verify_zip(a.verify_zip,version)
        else:print(version)
