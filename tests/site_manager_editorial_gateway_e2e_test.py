#!/usr/bin/env python3
"""Actual loopback Gateway wire client -> Node MCP -> Apache WordPress -> MariaDB.
The seed is a synthetic, ephemeral fixture, never a production content source.
"""
import base64
import hashlib
import json
import os
from pathlib import Path
import socket
import subprocess
import sys
import time
from urllib.request import urlopen

ROOT=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/"scripts"))
from site_manager_theme_large_mcp import ThemePackageMcpPlanClient, ThemePackageMcpTransportError

def verify_fixture(container,mode,*args):
    subprocess.run(["docker","exec","--user","www-data",container,"php","/tmp/editorial-gateway-fixture.php",mode,*map(str,args)],check=True,timeout=30)

def main():
    seed_path=Path(sys.argv[1])
    container=sys.argv[2]
    seed=json.loads(seed_path.read_text())
    payload=seed["payload"]
    raw=base64.b64decode(payload["image_base64"],validate=True)
    assert len(raw)==payload["manifest"]["image"]["bytes"]
    assert hashlib.sha256(raw).hexdigest()==payload["manifest"]["image"]["sha256"]
    with socket.socket() as sock:
        sock.bind(("127.0.0.1",0))
        port=sock.getsockname()[1]
    env=dict(os.environ,SITE_MANAGER_REST_BASE="http://127.0.0.1:8088/wp-json/site-manager/v1/",
        SITE_MANAGER_TOKEN=seed["token"],SITE_MANAGER_CONNECTION_ID=seed["connection_id"],
        SITE_MANAGER_EDITORIAL_ACCEPTANCE_ENABLED="true",SITE_MANAGER_TIMEOUT_MS="30000",
        HOST="127.0.0.1",PORT=str(port))
    node_dir=ROOT/"bridge/site-manager-mcp"
    process=subprocess.Popen(["node",str(node_dir/"dist/index.js")],cwd=node_dir,env=env,
        stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    try:
        for _ in range(120):
            assert process.poll() is None,"MCP exited before health"
            try:
                with urlopen(f"http://127.0.0.1:{port}/healthz",timeout=1) as r:
                    health=json.load(r)
                if health.get("ok") is True and health.get("connection_id")==seed["connection_id"]:
                    break
            except (OSError,ValueError):
                pass
            time.sleep(.25)
        else:
            raise AssertionError("MCP health unavailable")
        client=ThemePackageMcpPlanClient(f"http://127.0.0.1:{port}/mcp",seed["token"])
        result=client.accept_editorial_fixture(payload)
        assert result["connection_id"]==seed["connection_id"]
        assert result["generation"]==seed["generation"]
        assert result["site_url"]=="http://127.0.0.1:8088/"
        assert result["native_published"] is True and result["public_verified"] is False
        ids=[result[k] for k in ("post_id","attachment_id","reservation_id")]
        assert all(type(i) is int and i>0 for i in ids)
        assert seed["token"] not in json.dumps(result) and payload["image_base64"] not in json.dumps(result)
        print("EDITORIAL_GATEWAY_MCP_NATIVE_RECEIPT="+json.dumps(result))
        def denied(candidate):
            try:
                client.accept_editorial_fixture(candidate)
            except ThemePackageMcpTransportError:
                return
            raise AssertionError("unexpected editorial mutation authorization")
        replay=client.accept_editorial_fixture(payload)
        assert replay=={**result,"status":"readback_only"}, "exact original native receipt expected"
        denied({**payload,"manifest":{**payload["manifest"],"title":"Changed title"}})
        print("REAL_EDITORIAL_GATEWAY_READBACK=PASSED")
        denied({**payload,"manifest":{**payload["manifest"],"run_id":"gateway-fixture-002","slug":"sm-gateway-editorial-fixture-002"}})
        verify_fixture(container,"verify",*ids)
        verify_fixture(container,"revoke")
        denied(payload)
        denied({**payload,"manifest":{**payload["manifest"],"run_id":"gateway-fixture-003","slug":"sm-gateway-editorial-fixture-003"}})
        verify_fixture(container,"verify",*ids)
        print("REAL_EDITORIAL_GATEWAY_MCP_WORDPRESS=PASSED")
    finally:
        process.terminate()
        try:
            process.wait(timeout=5)
        except subprocess.TimeoutExpired:
            process.kill()
            process.wait(timeout=5)

if __name__=="__main__":
    main()
