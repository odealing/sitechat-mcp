#!/usr/bin/env python3
"""
Mock of Kestrel API Manager for WooCommerce (+ WooCommerce Subscriptions effects), for TESTING ONLY.

Implements the documented endpoint  /?wc-api=wc-am-api  with wc_am_action =
  activate, deactivate, status, product_list, information, update
following woocommerce.com/document/api-documentation/ (request keys and response fields).
Error responses use the documented shape: {success:false, code:"100", error, data:{error_code, error}, api_call_execution_time}.
Exact error wording of the real server may differ; the plugin must not depend on wording except where noted.

Test control (not part of the real API):  POST /__control  JSON {op: ...}
  reset | set_sub {key, status: active|on-hold|pending-cancel|cancelled|expired}
  refund {key} | revoke {key} | reactivate {key} | outage {mode: none|http503|timeout|html}
  transport {mode: any|query_only} | release {version} | log
Protected downloads: /download/<token>  (token signed, 5-minute expiry, bound to key+instance)
"""
import hmac, hashlib, json, os, ssl, sys, threading, time, urllib.parse
from http.server import ThreadingHTTPServer, BaseHTTPRequestHandler

SECRET = os.urandom(32)
HERE = os.path.dirname(os.path.abspath(__file__))
STATE_LOCK = threading.Lock()

NO_RES = "No licensing resources exist. Login to My Account to verify there are activations remaining, and the license key and product ID are correct."  # exact text from odealing.com (Kestrel API Manager)
PRODUCTS = {2543: "SiteChat MCP Monthly", 2544: "SiteChat MCP Annual", 2542: "SiteChat MCP Lifetime"}

def fresh_state():
    def res(pid, sub):
        return {"product_id": pid, "active": True, "sub": sub, "sub_status": "active" if sub else None,
                "next_payment": int(time.time()) + (30 if pid == 2543 else 365) * 86400 if sub else 0,
                "order_id": 1000 + pid, "sub_id": 5000 + pid if sub else None}
    return {
        "keys": {
            "MONTHLY-TEST-KEY-0001": {"resources": [res(2543, True)], "activations": {}},
            "ANNUAL-TEST-KEY-0002": {"resources": [res(2544, True)], "activations": {}},
            "LIFETIME-TEST-KEY-0003": {"resources": [res(2542, False)], "activations": {}},
            "MULTI-TEST-KEY-0004": {"resources": [res(2543, True), res(2542, False)], "activations": {}},
            "OTHERPRODUCT-KEY-0005": {"resources": [res(9999, False)], "activations": {}},
        },
        "outage": "none", "transport": "any", "release": "2.0.1", "log": [],
    }

STATE = fresh_state()

def err(msg, code="100"):
    return {"code": code, "error": msg, "data": {"error_code": code, "error": msg}, "success": False, "api_call_execution_time": "0.01 seconds"}

def counts(k):
    n = len(k["activations"])
    return {"unlimited_activations": False, "total_activations_purchased": 1, "total_activations": n, "activations_remaining": max(0, 1 - n)}

def resource(k, pid):
    for r in k["resources"]:
        if r["product_id"] == pid and r["active"]:
            return r
    return None

def handle_api(p, host):
    action = p.get("wc_am_action", "")
    key = p.get("api_key", "")
    if not action:
        return err("Missing required parameter: wc_am_action")
    if action in ("activate", "deactivate", "status", "product_list") and not key:
        return err("Missing required parameter: api_key")
    k = STATE["keys"].get(key)
    pid = int(p.get("product_id") or 0)
    inst = p.get("instance", "")
    if action == "product_list" and STATE.get("product_list") == "off":
        return err(NO_RES)
    if action == "product_list" and STATE.get("product_list") == "empty":
        return {"success": True, "data": {"product_list": []}}
    if action == "product_list":
        if not k or not any(r["active"] for r in k["resources"]):
            return err("No API resources exist.")
        subs = [{"product_title": PRODUCTS.get(r["product_id"], "Other"), "order_id": r["order_id"], "product_id": r["product_id"], "sub_id": r["sub_id"]} for r in k["resources"] if r["active"] and r["sub"]]
        non = [{"product_title": PRODUCTS.get(r["product_id"], "Other"), "order_id": r["order_id"], "product_id": r["product_id"]} for r in k["resources"] if r["active"] and not r["sub"]]
        return {"success": True, "data": {"product_list": {"wc_subs_resources": subs, "wc_subs_resources_total": len(subs), "non_wc_subs_resources": non, "non_wc_subs_resources_total": len(non)}}, "api_call_execution_time": "0.01 seconds"}
    if action in ("activate", "deactivate", "status"):
        if not pid or not inst:
            return err("Missing required parameter: product_id or instance")
        if not k:
            return err("The API Key could not be found.")
        r = resource(k, pid)
        if action == "deactivate":
            if inst in k["activations"]:
                del k["activations"][inst]
                c = counts(k)
                return {"success": True, "deactivated": True, "activations_remaining": str(c["activations_remaining"]), "message": "API Key deactivated.", "data": c}
            return err("The API Key could not be deactivated.")
        if not r:
            if not any(x["product_id"] == pid for x in k["resources"]):
                return err(NO_RES)
            return err(NO_RES)
        if action == "activate":
            if inst in k["activations"]:
                return err("Cannot activate API Key. The API Key has already been activated with the same unique instance ID sent with this request.")
            if len(k["activations"]) >= 1:
                return err("Cannot activate API Key. No activations remaining. You must deactivate an existing activation first.")
            k["activations"][inst] = {"object": p.get("object", ""), "product_id": pid, "version": p.get("version", "")}
            c = counts(k)
            return {"success": True, "activated": True, "message": "%d out of %d activations remaining" % (c["activations_remaining"], 1), "data": c}
        # status
        active = inst in k["activations"]
        c = counts(k); c["activated"] = active
        exp = {"wc_subs_resources": [], "non_wc_subs_resources": [], "wc_subs_resources_total": 0, "non_wc_subs_resources_total": 0}
        if r["sub"]:
            exp["wc_subs_resources"].append({"product_id": pid, "sub_id": r["sub_id"], "next_payment": time.strftime("%Y-%m-%d %H:%M:%S", time.gmtime(r["next_payment"])), "status": r["sub_status"]})
        else:
            exp["non_wc_subs_resources"].append({"product_id": pid, "access_expires": 0})
        c["api_key_expirations"] = exp
        return {"success": True, "status_check": "active" if active else "inactive", "data": c, "api_call_execution_time": "0.01 seconds"}
    if action in ("update", "information"):
        if not pid or not p.get("plugin_name"):
            return err("Missing required parameter: product_id or plugin_name")
        authed = bool(key and k and resource(k, pid) and inst in k.get("activations", {}))
        ver = STATE["release"]
        if action == "update":
            pkg = {"id": "sitechat-mcp", "slug": "sitechat-mcp", "plugin": p["plugin_name"], "new_version": ver, "url": "https://odealing.com/", "tested": "6.9", "requires": "6.0", "requires_php": "7.4", "upgrade_notice": "Test release " + ver, "package": ""}
            if authed:
                exp_t = int(time.time()) + 300
                sig = hmac.new(SECRET, ("%s|%s|%d" % (key, inst, exp_t)).encode(), hashlib.sha256).hexdigest()
                pkg["package"] = "https://%s/download/%s?exp=%d&k=%s&i=%s" % (host, sig, exp_t, hashlib.sha256(key.encode()).hexdigest()[:16], inst)
                pkg["product_id"] = pid
            return {"success": True, "data": {"package": pkg}, "api_call_execution_time": "0.01 seconds"}
        info = {"name": "SiteChat MCP", "version": ver, "slug": "sitechat-mcp", "author": "<a href=\"https://odealing.com/\">ODealing</a>", "homepage": "https://odealing.com/",
                "requires": "6.0", "tested": "6.9", "requires_php": "7.4", "last_updated": time.strftime("%Y-%m-%d"), "compatibility": {},
                "sections": {"description": "<p>Manage WordPress from ChatGPT &amp; Claude.</p>", "changelog": "<h4>" + ver + "</h4><ul><li>Test release.</li></ul>"}}
        d = {"info": info}
        if authed:
            d["package"] = {"product_id": pid}
            info["active_installs"] = 1
        return {"success": True, "data": d, "api_call_execution_time": "0.01 seconds"}
    return err("Unknown wc_am_action.")

def build_zip(version):
    """Release ZIP of the plugin with a bumped version (built from the repo for the test)."""
    import io, zipfile
    root = os.path.abspath(os.path.join(HERE, "..", "..", "wordpress-plugin"))
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as z:
        for dp, dn, fn in os.walk(root):
            for f in fn:
                full = os.path.join(dp, f)
                arc = "sitechat-mcp/" + os.path.relpath(full, root)
                data = open(full, "rb").read()
                if arc == "sitechat-mcp/sitechat-mcp.php":
                    t = data.decode()
                    import re
                    t = re.sub(r"(\* Version:\s*)[0-9.]+", r"\g<1>" + version, t)
                    t = re.sub(r"define\('SCMCP_VERSION', '[0-9.]+'\)", "define('SCMCP_VERSION', '%s')" % version, t)
                    data = t.encode()
                z.writestr(arc, data)
    return buf.getvalue()

class H(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"
    def log_message(self, *a): pass
    def _send(self, code, body, ctype="application/json"):
        b = body if isinstance(body, bytes) else json.dumps(body).encode()
        self.send_response(code); self.send_header("Content-Type", ctype); self.send_header("Content-Length", str(len(b))); self.end_headers(); self.wfile.write(b)
    def _params(self):
        u = urllib.parse.urlparse(self.path)
        q = dict(urllib.parse.parse_qsl(u.query))
        body = {}
        if self.command == "POST":
            n = int(self.headers.get("Content-Length") or 0)
            raw = self.rfile.read(n) if n else b""
            ct = self.headers.get("Content-Type", "")
            if raw and "json" in ct:
                body = json.loads(raw)
            elif raw:
                body = dict(urllib.parse.parse_qsl(raw.decode()))
        return u, q, body
    def do_GET(self): self.route()
    def do_POST(self): self.route()
    def route(self):
        u, q, body = self._params()
        if u.path == "/__control":
            return self.control(body)
        if u.path.startswith("/download/"):
            return self.download(u, q)
        if q.get("wc-api") != "wc-am-api":
            return self._send(404, b"not found", "text/plain")
        with STATE_LOCK:
            o = STATE["outage"]
            if o == "http503": return self._send(503, b"<html>Service Unavailable</html>", "text/html")
            if o == "html": return self._send(200, b"<!doctype html><html><body>Maintenance</body></html>", "text/html")
            if o == "timeout": time.sleep(20); return self._send(504, b"", "text/plain")
            params = dict(q) if STATE["transport"] == "query_only" else {**q, **body}
            params.pop("wc-api", None)
            logged = {k: ("***" if k == "api_key" else v) for k, v in params.items()}
            STATE["log"].append({"t": time.time(), "method": self.command, "action": params.get("wc_am_action"), "key_in_url": "api_key" in q, "params": logged})
            res = handle_api(params, self.headers.get("Host", "localhost"))
        self._send(200, res)
    def download(self, u, q):
        sig = u.path.split("/")[-1]; exp_t = int(q.get("exp", "0")); inst = q.get("i", "")
        with STATE_LOCK:
            ok = False
            for key, k in STATE["keys"].items():
                good = hmac.new(SECRET, ("%s|%s|%d" % (key, inst, exp_t)).encode(), hashlib.sha256).hexdigest()
                if hmac.compare_digest(good, sig) and exp_t > time.time() and inst in k["activations"] and any(r["active"] for r in k["resources"]):
                    ok = True
            ver = STATE["release"]
            STATE["log"].append({"t": time.time(), "action": "download", "ok": ok})
        if not ok:
            return self._send(403, b"Forbidden: invalid or expired download link", "text/plain")
        self._send(200, build_zip(ver), "application/zip")
    def control(self, b):
        global STATE
        op = b.get("op")
        with STATE_LOCK:
            k = STATE["keys"].get(b.get("key", ""))
            if op == "reset": STATE = fresh_state()
            elif op == "set_sub":   # WooCommerce Subscriptions status → API Manager resource availability
                for r in k["resources"]:
                    if r["sub"]:
                        r["sub_status"] = b["status"]
                        r["active"] = b["status"] in ("active", "pending-cancel")
                        if b["status"] == "active": r["next_payment"] = int(time.time()) + (30 if r["product_id"] == 2543 else 365) * 86400
            elif op == "refund":
                for r in k["resources"]: r["active"] = False
            elif op == "revoke":
                k["resources"] = []
            elif op == "reactivate":
                for r in k["resources"]: r["active"] = True; r["sub_status"] = "active" if r["sub"] else None
            elif op == "outage": STATE["outage"] = b["mode"]
            elif op == "product_list": STATE["product_list"] = b["mode"]
            elif op == "transport": STATE["transport"] = b["mode"]
            elif op == "release": STATE["release"] = b["version"]
            elif op == "log":
                return self._send(200, {"log": STATE["log"][-int(b.get("n", 20)):]})
            elif op == "activations":
                return self._send(200, {"activations": k["activations"]})
            else: return self._send(400, {"error": "unknown op"})
        self._send(200, {"ok": True})

if __name__ == "__main__":
    port = int(sys.argv[1]) if len(sys.argv) > 1 else 443
    cert, key = sys.argv[2], sys.argv[3]
    srv = ThreadingHTTPServer(("127.0.0.1", port), H)
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER); ctx.load_cert_chain(cert, key)
    srv.socket = ctx.wrap_socket(srv.socket, server_side=True)
    print("mock API Manager on https://localhost:%d" % port, flush=True)
    srv.serve_forever()
