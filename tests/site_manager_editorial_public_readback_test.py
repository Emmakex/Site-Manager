#!/usr/bin/env python3
"""Offline regression tests for the bounded public editorial verifier."""
import hashlib
from pathlib import Path
import socket
import sys
import unittest
from unittest.mock import patch

sys.path.insert(0,str(Path(__file__).resolve().parents[1]/"scripts"))
from site_manager_editorial_public_readback import (
    bound_url, public_addresses, verify_public_article, article_schema
)

HOME="https://example.test/"
PAGE=HOME+"blog/editorial/"
IMAGE=HOME+"wp-content/uploads/editorial.webp"
TITLE="Estrategia e innovación"
EXCERPT="Resumen editorial"
ALT="Imagen de prueba"
BYTES=b"RIFF\x04\x00\x00\x00WEBP"
DIGEST=hashlib.sha256(BYTES).hexdigest()
HTML=f"""<!doctype html><html lang="es"><head><title>{TITLE}</title>
<link rel="canonical" href="{PAGE}">
<meta name="description" content="{EXCERPT}">
<script type="application/ld+json">{{"@graph":[{{"@type":"BlogPosting"}}]}}</script>
</head><body><main><h1>{TITLE}</h1><img src="{IMAGE}" alt="{ALT}"></main></body></html>"""

class PublicReadbackTest(unittest.TestCase):
    def verify(self, html=HTML, headers=None, image=BYTES, status=200, **changes):
        requests=[]
        def get(url,limit,accept):
            requests.append(url)
            if url==PAGE:
                return status, {"content-type":"text/html; charset=UTF-8",**(headers or {})},html.encode()
            if url==IMAGE:
                return 200,{"content-type":"image/webp"},image
            self.fail("unexpected URL fetched")
        params=dict(home=HOME,permalink=PAGE,image_url=IMAGE,title=TITLE,excerpt=EXCERPT,
                    alt=ALT,stored_sha256=DIGEST,get=get)
        params.update(changes)
        return verify_public_article(**params), requests

    def test_complete(self):
        r,requests=self.verify()
        self.assertTrue(r["verified"])
        self.assertEqual(requests,[PAGE,IMAGE])
        self.assertEqual(r["image_http_status"],200)
        self.assertNotIn(TITLE,str(r))

    def test_noindex_and_none(self):
        for value in ("noindex","Googlebot: none","noindex, follow"):
            self.assertFalse(self.verify(headers={"x-robots-tag":value})[0]["verified"])
        self.assertFalse(self.verify(HTML.replace("</head>",'<meta name="bingbot" content="noindex"></head>'))[0]["verified"])

    def test_missing_or_wrong_signals(self):
        for html in (
            HTML.replace(PAGE,HOME+"wrong/"),
            HTML.replace(EXCERPT,"wrong"),
            HTML.replace('"BlogPosting"','"Organization"'),
            HTML.replace('"BlogPosting"','oops'),
            HTML.replace(ALT,"wrong"),
            HTML.replace("<h1>","<h2>").replace("</h1>","</h2>"),
            HTML.replace("</main>","<h1>Extra</h1></main>"),
            HTML.replace("</head>",f'<link rel="canonical" href="{PAGE}"></head>'),
            HTML.replace("<img","<template><img").replace("</main>","</template></main>"),
            HTML.replace(IMAGE,"https://other.example/image.webp"),
        ):
            self.assertFalse(self.verify(html)[0]["verified"],html)

    def test_http_and_media(self):
        for status in (301,302,404,500):
            r,requests=self.verify(status=status)
            self.assertFalse(r["verified"])
            self.assertEqual(requests,[PAGE])
        self.assertFalse(self.verify(image=BYTES+b"x")[0]["verified"])
        r,requests=self.verify(image_url="https://other.example/file.webp")
        self.assertFalse(r["verified"])
        self.assertEqual(requests,[])

    def test_scope_and_dns(self):
        for u in ("http://example.test/blog/","https://user@example.test/blog/",
                  "https://example.test:444/blog/","https://example.test.evil/blog/",
                  "https://example.test/blog/%2e%2e/x","https://example.test/blog/%2f/x",
                  "https://example.test/blog/#fragment","https://example.test/blog/\n"):
            with self.assertRaises(ValueError):
                bound_url(HOME,u)
        with self.assertRaises(ValueError):
            bound_url(HOME+"staging/",PAGE)
        def result(ip):
            return (socket.AF_INET,socket.SOCK_STREAM,6,"",(ip,443))
        with patch("socket.getaddrinfo",return_value=[result("93.184.216.34")]):
            self.assertEqual(public_addresses("example.test"),["93.184.216.34"])
        for ip in ("127.0.0.1","10.1.2.3","169.254.169.254","224.0.0.1","192.0.2.1"):
            with patch("socket.getaddrinfo",return_value=[result("93.184.216.34"),result(ip)]):
                with self.assertRaises(ValueError):
                    public_addresses("example.test")

    def test_schema_structure(self):
        self.assertTrue(article_schema({"@graph":[{"@type":["Thing","https://schema.org/Article"]}]}))
        self.assertFalse(article_schema({"description":"BlogPosting"}))
        self.assertFalse(article_schema({"@type":{"unexpected":"Article"}}))

if __name__=="__main__":
    unittest.main()
