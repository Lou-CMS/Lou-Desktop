"""An FTPS server with a self-signed certificate, for the publish tests: ftps-server.py <port> <user> <password> <folder>"""
import subprocess
import sys
import tempfile

from pyftpdlib.authorizers import DummyAuthorizer
from pyftpdlib.handlers import TLS_FTPHandler
from pyftpdlib.servers import FTPServer

port, user, password, folder = sys.argv[1:5]
pem = tempfile.mkdtemp() + "/server.pem"
subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "30", "-subj", "/CN=shared.example.net",
                "-addext", "subjectAltName=DNS:shared.example.net", "-keyout", pem, "-out", pem + ".crt"], check=True, capture_output=True)
with open(pem, "a") as out, open(pem + ".crt") as crt:
    out.write(crt.read())
auth = DummyAuthorizer()
auth.add_user(user, password, folder, perm="elradfmwMT")
handler = TLS_FTPHandler
handler.authorizer = auth
handler.certfile = pem
handler.tls_control_required = True   # the password never travels readable
handler.tls_data_required = True
FTPServer(("127.0.0.1", int(port)), handler).serve_forever()
