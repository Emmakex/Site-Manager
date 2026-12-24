#!/usr/bin/env python3
"""Exercise the proposed SVN publishing transaction on a disposable LOCAL repository only."""
import importlib.util
import pathlib
import subprocess
import tempfile
import zipfile

spec = importlib.util.spec_from_file_location("guard", pathlib.Path(__file__).with_name("wordpress-release-guard.py"))
guard = importlib.util.module_from_spec(spec)
spec.loader.exec_module(guard)

def svn(*args):
    return subprocess.check_output(["svn", "--non-interactive", "--no-auth-cache", *map(str,args)], text=True, timeout=60)

def write_tree(root, files):
    for name, data in files.items():
        dest = root / name
        dest.parent.mkdir(parents=True, exist_ok=True)
        dest.write_bytes(data)

def revision(url):
    return int(svn("info", "--show-item", "revision", url).strip())

def read_tree(url, dest):
    svn("export", "--quiet", "--ignore-externals", url, dest)
    return guard.tree_files(dest)

def fixture_files(slug, version):
    main, constant = guard.CONFIG[slug]
    php = ("<?php\n/*\n * Version: "+version+"\n * Text Domain: "+slug+"\n */\ndefine('"+constant+"', '"+version+"');\n").encode()
    return {main:php, "readme.txt":("Stable tag: "+version+"\n").encode(),
            "assets/admin.css":("/* "+version+" */\n").encode()}

def publish_local(root, url, slug, version, zip_path, expected_sha, baseline):
    # No HTTP, HTTPS, credentials, or remote SVN allowed in this rehearsal.
    guard.require(url == (root/"repository").as_uri() and url.startswith("file://"), "Local fixture only")
    guard.require(guard.sha(zip_path.read_bytes())==expected_sha, "ZIP SHA mismatch")
    files=guard.zip_files(zip_path,slug)
    guard.require(guard.metadata(files,slug)==(version,)*3,"Candidate version mismatch")
    with tempfile.TemporaryDirectory(dir=root) as work:
        work=pathlib.Path(work)
        wc=work/"wc"
        svn("checkout","--quiet",url,wc)
        trunk=wc/"trunk"
        old=guard.tree_files(trunk)
        header,runtime,stable=guard.metadata(old,slug)
        guard.require(header==runtime==stable,"Inconsistent current metadata")
        guard.require(guard.version_key(version)>guard.version_key(stable),"Version must increase")
        tag=wc/"tags"/version
        guard.require(not tag.exists(),"Tag already exists")
        guard.equal(baseline,guard.manifest(old),"Approved baseline")
        guard.equal(baseline,guard.manifest(guard.tree_files(wc/"tags"/stable)),"Current tag baseline")
        before_revision=revision(url)
        # Delete tracked obsolete files, write only the accepted candidate bytes.
        for name in sorted(old.keys()-files.keys()):
            svn("delete","--force",trunk/name)
        write_tree(trunk,files)
        svn("add","--force","--no-ignore",trunk)
        write_tree(tag,files)
        svn("add","--force","--no-ignore",tag)
        guard.equal(guard.manifest(files),guard.manifest(guard.tree_files(trunk)),"Staged trunk")
        guard.equal(guard.manifest(files),guard.manifest(guard.tree_files(tag)),"Staged tag")
        guard.require(revision(url)==before_revision,"Concurrent revision change")
        # Commit trunk and new tag together, not the directory assets.
        svn("commit","-m","Disposable release rehearsal "+slug+" "+version,trunk,tag)
        guard.require(revision(url)==before_revision+1,"Expected one atomic commit")
        for part in ("trunk","tags/"+version):
            guard.equal(guard.manifest(files),guard.manifest(read_tree(url+"/"+part,work/("export-"+part.replace("/","-")))),part)

def must_fail(fn,label):
    try:
        fn()
    except ValueError:
        print("EXPECTED_REJECTION",label)
    else:
        raise AssertionError("Unexpected success: "+label)

def self_test(slug):
    with tempfile.TemporaryDirectory(prefix="svn-release-rehearsal-") as d:
        root=pathlib.Path(d)
        repo=root/"repository"
        subprocess.run(["svnadmin","create",str(repo)],check=True,timeout=30)
        url=repo.as_uri()
        seed=root/"seed"
        old=fixture_files(slug,"1.0.0")
        old["obsolete.txt"]=b"obsolete"
        write_tree(seed/"trunk",old)
        write_tree(seed/"tags"/"1.0.0",old)
        write_tree(seed/"assets",{"icon.png":b"directory artwork sentinel"})
        svn("import","--quiet","-m","Seed existing release",seed,url)
        baseline=guard.manifest(old)
        new=fixture_files(slug,"1.1.0")
        new["src/new.php"]=b"<?php // fixture\n"
        zpath=root/"release.zip"
        with zipfile.ZipFile(zpath,"w") as z:
            for name,data in new.items():
                z.writestr(slug+"/"+name,data)
        digest=guard.sha(zpath.read_bytes())
        initial=revision(url)
        must_fail(lambda:publish_local(root,url,slug,"1.1.0",zpath,"0"*64,baseline),"wrong checksum")
        must_fail(lambda:publish_local(root,url,slug,"1.2.0",zpath,digest,baseline),"wrong metadata")
        wrong=dict(baseline);wrong["assets/admin.css"]="0"*64
        must_fail(lambda:publish_local(root,url,slug,"1.1.0",zpath,digest,wrong),"stale plan")
        guard.require(revision(url)==initial,"Rejection wrote SVN")
        publish_local(root,url,slug,"1.1.0",zpath,digest,baseline)
        committed=revision(url)
        must_fail(lambda:publish_local(root,url,slug,"1.1.0",zpath,digest,baseline),"duplicate/non-increasing release")
        guard.require(revision(url)==committed,"Retry changed SVN")
        guard.equal(baseline,guard.manifest(read_tree(url+"/tags/1.0.0",root/"old-tag")),"Historical tag preserved")
        guard.require(read_tree(url+"/assets",root/"assets-check")=={"icon.png":b"directory artwork sentinel"},"Directory assets changed")
        print("LOCAL_SVN_RELEASE_TRANSACTION_VERIFIED",slug)

if __name__=="__main__":
    for slug in guard.CONFIG:
        self_test(slug)
