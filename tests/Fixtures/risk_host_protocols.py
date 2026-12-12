"""Verify actual TLS H1/H2 ingress with no protocol fallback."""
import json
import ssl
import sys
from pathlib import Path

import httpx

AUTHORITY = "localhost:19104"
CASES = (("GET", "/ordinary", 200), ("POST", "/login", 200),
         ("POST", "/challenge", 429), ("POST", "/deny", 403))
MAX_BODY = 8192


def verify(protocol, path, expected, status, headers, body):
    if status != expected or len(body) > MAX_BODY:
        raise RuntimeError(f"{protocol} {path}: unexpected response {status}")
    data = json.loads(body)
    if path == "/ordinary":
        if not (data["pid"] == data["runtime_pid"] and data["request_id"] and data["sapi"] == "cli"):
            raise RuntimeError("Ordinary route did not reach the Runwire host")
    elif not (data["status"] == status and data["sapi"] == "fpm-fcgi"
              and headers.get("cache-control") == "no-store"):
        raise RuntimeError("Protected response did not preserve FPM status and cache policy")
    print(f"{protocol} {path}: {status}", flush=True)
    return {"protocol": protocol, "route": path, "status": status, "pid": data["pid"]}


def main():
    cafile, evidence = sys.argv[1:]
    context = ssl.create_default_context(cafile=cafile)
    results = []
    for protocol in ("HTTP/1.1", "HTTP/2"):
        with httpx.Client(verify=context, trust_env=False, timeout=5,
                          http1=protocol == "HTTP/1.1", http2=protocol == "HTTP/2") as client:
            for method, path, expected in CASES:
                with client.stream(method, f"https://{AUTHORITY}{path}") as response:
                    if response.http_version != protocol:
                        raise RuntimeError(f"Expected {protocol}; negotiated {response.http_version}")
                    body = bytearray()
                    for chunk in response.iter_bytes():
                        if len(chunk) > MAX_BODY - len(body):
                            raise RuntimeError("Response exceeds fixture bound")
                        body.extend(chunk)
                    results.append(verify(protocol, path, expected, response.status_code,
                                          response.headers, bytes(body)))
    Path(evidence).write_text(json.dumps(results, indent=2) + "\n")


if __name__ == "__main__":
    main()
