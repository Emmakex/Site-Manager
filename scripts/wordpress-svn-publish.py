#!/usr/bin/env python3
"""Plan and apply an exact, atomic SVN release. Public writes require protected CI."""
import argparse
import importlib.util
import json
import os
import pathlib
import re
import subprocess
import tempfile
import urllib.parse
import xml.etree.ElementTree as ET
import zipfile

spec=importlib.util.spec_from_file_location("guard",pathlib.Path(__file__).with_name("wordpress-release-guard.py"))
g=importlib.util.module_from_spec(spec)
spec.loader.exec_module(g)
REPOS={"kairoseth-ai-transparency":"Emmakex/AI-Transparency","emmake-site-manager":"Emmakex/Site-Manager"}

def require(ok,msg):
    if not ok: raise ValueError(msg)

def cli(command,*args,password=None):
    env=dict(os.environ)
    env.pop("WP_SVN_PASSWORD",None)
    flags=["--non-interactive","--no-auth-cache"]
    if password is not None:
        flags+=["--username","eduardoyauri","--password-from-stdin"]
    p=subprocess.run([command,*flags,*map(str,args)],input=None if password is None else password+"\n",
        env=env,text=True,stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=240)
    if p.returncode:
        # Never include secret-bearing diagnostics in logs.
        if password is not None: raise RuntimeError("Authenticated SVN transaction failed; inspect remote state before retrying.")
        raise RuntimeError(command+" failed: "+p.stderr[:1000])
    return p.stdout

def rev(url):
    return int(cli("svn","info","--show-item","revision",url).strip())

def path_url(root,name):
    return root+"/"+"/".join(urllib.parse.quote(p,safe="") for p in name.split("/"))

def export(root,part,revision,dest):
    cli("svn","export","--quiet","--ignore-externals","-r",revision,path_url(root,part)+"@"+str(revision),dest)
    return g.tree_files(dest)

def tags(root,revision):
    data=cli("svn","ls","--xml","-r",revision,root+"/tags@"+str(revision))
    return {e.findtext("name") for e in ET.fromstring(data).findall(".//entry")}

def baseline(root,slug,work):
    r=rev(root)
    trunk=export(root,"trunk",r,work/"trunk")
    current=g.metadata(trunk,slug)
    require(current[0]==current[1]==current[2],"Inconsistent current SVN metadata")
    g.version_key(current[2])
    old=export(root,"tags/"+current[2],r,work/"stable")
    g.equal(g.manifest(trunk),g.manifest(old),"Existing trunk/stable tag")
    return r,current[2],trunk,tags(root,r)

def candidate(path,slug,version,digest):
    g.version_key(version)
    require(re.fullmatch(r"[a-f0-9]{64}",digest),"Invalid digest")
    require(g.sha(path.read_bytes())==digest,"Source SHA-256 mismatch")
    files=g.zip_files(path,slug)
    require(g.metadata(files,slug)==(version,)*3,"Package metadata mismatch")
    return files

def plan(root,slug,version,path,digest):
    files=candidate(path,slug,version,digest)
    with tempfile.TemporaryDirectory() as d:
        r,old,trunk,existing=baseline(root,slug,pathlib.Path(d))
        require(g.version_key(version)>g.version_key(old),"Version must increase")
        require(version not in existing,"Tag already exists")
        return {"slug":slug,"version":version,"sha256":digest,"base_revision":r,
                "previous_version":old,"previous_manifest":g.manifest(trunk),
                "next_manifest":g.manifest(files),"diff":g.diff(g.manifest(trunk),g.manifest(files))}

def dirs(files):
    return {p.as_posix() for n in files for p in pathlib.PurePosixPath(n).parents if p.as_posix()!="."}

def apply(root,slug,version,path,digest,approved,password=None):
    files=candidate(path,slug,version,digest)
    require((approved["slug"],approved["version"],approved["sha256"])==(slug,version,digest),"Plan identity mismatch")
    g.equal(approved["next_manifest"],g.manifest(files),"Approved candidate")
    with tempfile.TemporaryDirectory() as d:
        work=pathlib.Path(d)
        r,old,trunk,existing=baseline(root,slug,work)
        require(old==approved["previous_version"],"Current stable version changed")
        g.equal(approved["previous_manifest"],g.manifest(trunk),"Approved SVN baseline")
        require(g.version_key(version)>g.version_key(old) and version not in existing,"Existing or non-increasing tag")
        # Reject directory/file conversions rather than risk unplanned tree changes.
        olddirs,newdirs=dirs(trunk),dirs(files)
        require(not(set(trunk)&newdirs or set(files)&olddirs),"File/directory conversion needs manual review")
        ops=[]
        def action(*parts): ops.extend(map(str,parts))
        # Remove obsolete files and empty obsolete parent directories.
        for n in sorted(set(trunk)-set(files)):
            action("rm",path_url(root,"trunk/"+n))
        # Preserve empty historical directories; manifest defines file parity.
        for n in sorted(newdirs-olddirs,key=lambda x:(x.count("/"),x)):
            # An empty versioned directory may already exist; refuse safely if mkdir conflicts.
            action("mkdir",path_url(root,"trunk/"+n))
        source=work/"candidate";source.mkdir()
        for n,data in files.items():
            dest=source/n;dest.parent.mkdir(parents=True,exist_ok=True);dest.write_bytes(data)
        for n,data in sorted(files.items()):
            if trunk.get(n)!=data: action("put",source/n,path_url(root,"trunk/"+n))
        tag="tags/"+version
        action("mkdir",path_url(root,tag))
        for n in sorted(newdirs,key=lambda x:(x.count("/"),x)):
            action("mkdir",path_url(root,tag+"/"+n))
        for n in sorted(files):
            action("put",source/n,path_url(root,tag+"/"+n))
        # Keep the transaction within one SVN revision and pin the fresh baseline.
        args=work/"operations.txt"
        args.write_text("\n".join(ops)+"\n")
        out=cli("svnmucc","-r",r,"-m","Publish "+slug+" "+version,"-X",args,password=password)
        match=re.search(r"\br(\d+)\b",out)
        require(match,"Commit revision not returned; inspect remote state, do not retry")
        committed=int(match.group(1))
        require(committed>r,"Unexpected SVN commit revision")
        for part in ("trunk",tag):
            for check_revision,label in ((committed,"committed"),(rev(root),"current")):
                tree=export(root,part,check_revision,work/(label+"-"+part.replace("/","-")))
                g.equal(g.manifest(files),g.manifest(tree),label+" "+part)
        print("SVN_RELEASE_COMMIT_VERIFIED",committed)
        return committed

def write(root,files):
    for n,b in files.items():
        p=root/n;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(b)

def fixture(slug,v):
    main,constant=g.CONFIG[slug]
    return {main:("<?php\n/*\n * Version: "+v+"\n * Text Domain: "+slug+"\n */\ndefine('"+constant+"','"+v+"');\n").encode(),
        "readme.txt":("Stable tag: "+v+"\n").encode(),"assets/admin.css":v.encode()}

def self_test():
    for slug in REPOS:
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);repo=root/"repo"
            subprocess.run(["svnadmin","create",str(repo)],check=True)
            url=repo.as_uri();old=fixture(slug,"1.0.0");old["obsolete.txt"]=b"old"
            write(root/"seed/trunk",old);write(root/"seed/tags/1.0.0",old)
            write(root/"seed/assets",{"icon.png":b"sentinel"})
            cli("svn","import","--quiet","-m","seed",root/"seed",url)
            files=fixture(slug,"1.1.0");files["src/new.php"]=b"<?php // test"
            p=root/"candidate.zip"
            with zipfile.ZipFile(p,"w") as z:
                for n,b in files.items(): z.writestr(slug+"/"+n,b)
            digest=g.sha(p.read_bytes());approved=plan(url,slug,"1.1.0",p,digest)
            start=rev(url)
            for bad in (dict(approved,sha256="0"*64),dict(approved,previous_manifest={})):
                try: apply(url,slug,"1.1.0",p,digest,bad)
                except ValueError: pass
                else: raise AssertionError("Invalid plan accepted")
                require(rev(url)==start,"Rejected plan wrote SVN")
            result=apply(url,slug,"1.1.0",p,digest,approved)
            require(result==start+1,"Expected atomic commit")
            try: apply(url,slug,"1.1.0",p,digest,approved)
            except ValueError: pass
            else: raise AssertionError("Duplicate publication accepted")
            require(rev(url)==result,"Duplicate mutated SVN")
            g.equal(g.manifest(old),g.manifest(export(url,"tags/1.0.0",result,root/"old")),"Historical tag")
            require(export(url,"assets",result,root/"art")=={"icon.png":b"sentinel"},"Directory assets changed")
            print("PRODUCTION_TRANSACTION_LOCAL_TEST_PASSED",slug)

def main():
    a=argparse.ArgumentParser(description=__doc__)
    a.add_argument("mode",choices=("self-test","plan","publish"))
    a.add_argument("--slug",choices=REPOS)
    a.add_argument("--version")
    a.add_argument("--zip",type=pathlib.Path)
    a.add_argument("--sha256")
    a.add_argument("--plan",type=pathlib.Path)
    args=a.parse_args()
    if args.mode=="self-test": self_test();return
    require(all((args.slug,args.version,args.zip,args.sha256,args.plan)),"Missing release inputs")
    root="https://plugins.svn.wordpress.org/"+args.slug
    if args.mode=="plan":
        report=plan(root,args.slug,args.version,args.zip,args.sha256)
        args.plan.write_text(json.dumps(report,indent=2,sort_keys=True)+"\n")
        print(json.dumps({k:v for k,v in report.items() if not k.endswith("manifest")},indent=2))
        return
    require(os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("GITHUB_EVENT_NAME")=="workflow_dispatch"
        and os.environ.get("GITHUB_REF")=="refs/heads/main"
        and os.environ.get("GITHUB_REPOSITORY","").casefold()==REPOS[args.slug].casefold()
        and os.environ.get("WP_SVN_ENABLED")=="true","Protected main dispatch required")
    require(os.environ.get("WP_SVN_CONFIRM")=="PUBLICAR "+args.version+" "+args.sha256,"Explicit version/hash confirmation required")
    password=os.environ.pop("WP_SVN_PASSWORD","")
    require(password and "\n" not in password and "\r" not in password,"Missing or invalid SVN credential")
    apply(root,args.slug,args.version,args.zip,args.sha256,json.loads(args.plan.read_text()),password)
    print("SVN_WRITE_COMPLETE_PUBLIC_DOWNLOAD_VERIFICATION_PENDING")

if __name__=="__main__":main()
