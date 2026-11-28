#!/usr/bin/env python3
"""Independent, bounded public article readback for a future editorial Gateway.

Only trusted enrolled site URL and verified native receipt URLs may be passed
by the integration. No caller-supplied arbitrary URLs, credentials, redirects,
HTML persistence or writes. Indexability means observed HTML/header directives
only: crawl rules, indexing and search ranking are separate concerns.
"""
from __future__ import annotations

import hashlib
import http.client
import ipaddress
import json
import re
import socket
import ssl
import time
from html.parser import HTMLParser
from urllib.parse import urljoin, urlsplit

MAX_HTML = 3_000_000
MAX_IMAGE = 2_000_000
ARTICLE_TYPES = {"Article", "BlogPosting", "NewsArticle"}
CHECKS = ("canonical_exact", "indexable", "schema_present",
          "description_present", "featured_image_present", "title_exact")


def checked_url(value: str):
    if (not isinstance(value, str) or not 1 <= len(value) <= 2048
            or any(ord(c) < 33 or ord(c) > 126 for c in value) or "\\" in value):
        raise ValueError("invalid public URL")
    u = urlsplit(value)
    if (u.scheme != "https" or not u.hostname or u.username is not None
            or u.password is not None or u.fragment or u.port not in (None, 443)
            or not re.fullmatch(r"[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?", u.hostname)
            or "." not in u.hostname or u.hostname.endswith(".local")
            or re.search(r"%0[0-9a-f]|%1[0-9a-f]|%7f|%2f|%5c", u.path, re.I)):
        raise ValueError("invalid public HTTPS URL")
    return u


def bound_url(home: str, target: str) -> str:
    root = checked_url(home)
    url = checked_url(target)
    root_path = root.path.rstrip("/") + "/"
    if (root.query or (url.hostname, url.port or 443) != (root.hostname, root.port or 443)
            or not url.path.startswith(root_path)
            or any(x in (".", "..") for x in url.path.split("/"))
            or re.search(r"%2e", url.path, re.I)):
        raise ValueError("target outside enrolled site")
    return target


def public_addresses(host: str) -> list[str]:
    resolved = socket.getaddrinfo(host, 443, type=socket.SOCK_STREAM)
    addresses = sorted({entry[4][0] for entry in resolved})
    if not addresses or len(addresses) > 32:
        raise ValueError("invalid DNS result")
    for address in addresses:
        ip = ipaddress.ip_address(address)
        if (not ip.is_global or ip.is_multicast or ip.is_reserved
                or ip.is_loopback or ip.is_link_local
                or getattr(ip, "ipv4_mapped", None) is not None
                or getattr(ip, "scope_id", None) is not None):
            raise ValueError("nonpublic DNS address")
    return addresses


class PinnedHTTPS(http.client.HTTPSConnection):
    """Connect to the validated numeric IP, preserving certificate/SNI host."""
    def __init__(self, host: str, address: str):
        super().__init__(host, 443, timeout=8, context=ssl.create_default_context())
        self.address = address

    def connect(self):
        raw = socket.create_connection((self.address, 443), timeout=self.timeout)
        try:
            self.sock = self._context.wrap_socket(raw, server_hostname=self.host)
        except BaseException:
            raw.close()
            raise


def public_get(url: str, max_bytes: int, accept: str):
    """One anonymous HTTPS GET; never follow redirects or trust page URLs."""
    parsed = checked_url(url)
    ip = public_addresses(parsed.hostname)[0]
    conn = PinnedHTTPS(parsed.hostname, ip)
    deadline = time.monotonic() + 15
    try:
        path = parsed.path or "/"
        if parsed.query:
            path += "?" + parsed.query
        conn.request("GET", path, headers={"Accept": accept, "Accept-Encoding": "identity",
                     "User-Agent": "SiteManager-EditorialReadback/1.0", "Connection": "close"})
        response = conn.getresponse()
        headers = {}
        for key, value in response.getheaders():
            k = key.lower()
            headers[k] = headers.get(k, "") + (", " if k in headers else "") + value
        if response.status != 200:
            return response.status, headers, b""
        if headers.get("content-encoding", "identity").lower() != "identity":
            return response.status, headers, b""
        size = headers.get("content-length")
        if size is not None and (not size.isdecimal() or int(size) > max_bytes):
            return response.status, headers, b""
        body = bytearray()
        while len(body) <= max_bytes:
            if time.monotonic() > deadline:
                raise TimeoutError("public readback deadline")
            chunk = response.read1(min(65536, max_bytes + 1 - len(body)))
            if not chunk:
                break
            body.extend(chunk)
        return response.status, headers, bytes(body) if len(body) <= max_bytes else b""
    finally:
        conn.close()


def normalized(text: str) -> str:
    return " ".join(text.split())


def noindex(value: str) -> bool:
    return re.search(r"(?<![\w-])(?:noindex|none)(?![\w-])", value, re.I) is not None


def article_schema(value, depth=0) -> bool:
    if depth > 16:
        return False
    if isinstance(value, list):
        return any(article_schema(x, depth + 1) for x in value)
    if not isinstance(value, dict):
        return False
    types = value.get("@type", [])
    if isinstance(types, str):
        types = [types]
    if isinstance(types, list) and any(
        isinstance(t, str) and (t in ARTICLE_TYPES or t in {
            "https://schema.org/" + name for name in ARTICLE_TYPES}) for t in types
    ):
        return True
    return article_schema(value.get("@graph"), depth + 1)


class ArticleParser(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.head = False
        self.body = False
        self.unsafe_depth = 0
        self.canonicals = []
        self.descriptions = []
        self.noindex = False
        self.images = []
        self.h1 = []
        self.h1_parts = None
        self.script = False
        self.jsonld = None
        self.schema = False
        self.invalid = False

    def handle_starttag(self, tag, attrs):
        if tag in {"template", "noscript"}:
            self.unsafe_depth += 1
        if self.unsafe_depth:
            return
        a = dict(attrs)
        if len(a) != len(attrs):
            self.invalid = True
        if tag == "head":
            self.head = True
        elif tag == "body":
            self.body = True
        elif tag == "link" and self.head and "canonical" in (a.get("rel") or "").lower().split():
            self.canonicals.append(a.get("href") or "")
        elif tag == "meta" and self.head:
            name = (a.get("name") or "").lower()
            content = a.get("content") or ""
            if name == "description":
                self.descriptions.append(content)
            elif name == "robots" or name.endswith("bot"):
                self.noindex |= noindex(content)
        elif tag == "h1" and self.body:
            if self.h1_parts is not None:
                self.invalid = True
            self.h1_parts = []
        elif tag == "img" and self.body:
            self.images.append((a.get("src") or "", a.get("alt") or ""))
        elif tag == "script":
            self.script = True
            if (a.get("type") or "").lower() == "application/ld+json" and not a.get("src"):
                self.jsonld = []

    def handle_endtag(self, tag):
        if self.unsafe_depth:
            if tag in {"template", "noscript"}:
                self.unsafe_depth -= 1
            return
        if tag == "head":
            self.head = False
        elif tag == "body":
            self.body = False
        elif tag == "h1" and self.h1_parts is not None:
            self.h1.append(normalized("".join(self.h1_parts)))
            self.h1_parts = None
        elif tag == "script":
            if self.jsonld is not None:
                try:
                    self.schema |= article_schema(json.loads("".join(self.jsonld)))
                except (ValueError, RecursionError):
                    pass
            self.script = False
            self.jsonld = None

    def handle_data(self, data):
        if self.unsafe_depth:
            return
        if self.jsonld is not None:
            self.jsonld.append(data)
        elif self.h1_parts is not None and not self.script:
            self.h1_parts.append(data)


def verify_public_article(home: str, permalink: str, image_url: str,
                          title: str, excerpt: str, alt: str,
                          stored_sha256: str, *, get=public_get) -> dict:
    """Return bounded booleans/HTTP statuses only, no raw content or URLs."""
    result = {"verified": False, "http_status": None, "image_http_status": None,
              **dict.fromkeys(CHECKS, False)}
    try:
        bound_url(home, permalink)
        bound_url(home, image_url)
        if (not all(isinstance(v, str) and 0 < len(v) <= limit and v.strip()
                    for v, limit in ((title, 512), (excerpt, 4000), (alt, 800)))
                or not isinstance(stored_sha256, str)
                or not re.fullmatch(r"[a-f0-9]{64}", stored_sha256)):
            return result
        status, headers, body = get(permalink, MAX_HTML, "text/html")
        result["http_status"] = status
        if status != 200 or not 0 < len(body) <= MAX_HTML or headers.get(
                "content-type", "").split(";")[0].strip().lower() != "text/html":
            return result
        parser = ArticleParser()
        parser.feed(body.decode("utf-8", errors="strict"))
        parser.close()
        if parser.invalid or parser.h1_parts is not None:
            return result
        result.update(
            canonical_exact=parser.canonicals == [permalink],
            indexable=not parser.noindex and not noindex(headers.get("x-robots-tag", "")),
            schema_present=parser.schema,
            description_present=len(parser.descriptions) == 1
                and normalized(parser.descriptions[0]) == normalized(excerpt),
            title_exact=parser.h1 == [normalized(title)],
        )
        # No fetch of links discovered in HTML: only the verified native media URL.
        image_match = any(normalized(a) == normalized(alt) and urljoin(permalink, src) == image_url
                          for src, a in parser.images if src)
        if image_match:
            image_status, ih, data = get(image_url, MAX_IMAGE, "image/webp")
            result["image_http_status"] = image_status
            result["featured_image_present"] = (
                image_status == 200 and ih.get("content-type", "").split(";")[0].strip().lower() == "image/webp"
                and 12 <= len(data) <= MAX_IMAGE and data[:4] == b"RIFF" and data[8:12] == b"WEBP"
                and hashlib.sha256(data).hexdigest() == stored_sha256)
        result["verified"] = all(result[k] for k in CHECKS)
    except (ValueError, OSError, http.client.HTTPException, RecursionError):
        pass
    return result
