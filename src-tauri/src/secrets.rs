//! Secrets (deploy passwords, API tokens) in the OS keychain: Windows Credential Manager, macOS Keychain, Linux
//! Secret Service (GNOME Keyring, KWallet). Never inside the site or its .lou file.
//!
//! Each site window's PHP server gets its own token (LOU_DESKTOP_SECRETS="<port> <token>") for a small broker on
//! 127.0.0.1: one JSON line in, one JSON line out. The token decides the site, so a site's PHP reaches only its own
//! secrets (keychain entry "Lou Desktop" / "<site id>:<name>"). The site windows themselves get no access: the admin
//! asks PHP, PHP asks the broker. Where the OS has no keychain, the broker says "unavailable" and PHP falls back to
//! an encrypted file in the app data folder (php/src/Secrets.php).

use std::collections::HashMap;
use std::io::{BufRead, BufReader, Read, Write};
use std::net::{TcpListener, TcpStream};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use serde_json::{json, Value};

pub const SERVICE: &str = "Lou Desktop";
const MAX_LINE: u64 = 64 * 1024;
const MAX_VALUE: usize = 16 * 1024;

/// Where secrets are kept: the keychain in the app, a map in tests.
pub trait Store: Send + Sync {
    /// Ok(None) when there is no such secret; Err((unavailable, message)).
    fn get(&self, account: &str) -> Result<Option<String>, (bool, String)>;
    fn set(&self, account: &str, value: &str) -> Result<(), (bool, String)>;
    fn delete(&self, account: &str) -> Result<(), (bool, String)>;
}

pub struct Keychain;

fn keyring_error(e: keyring::Error) -> (bool, String) {
    let unavailable = matches!(e, keyring::Error::PlatformFailure(_) | keyring::Error::NoStorageAccess(_));
    (unavailable, e.to_string())
}

impl Store for Keychain {
    fn get(&self, account: &str) -> Result<Option<String>, (bool, String)> {
        let entry = keyring::Entry::new(SERVICE, account).map_err(keyring_error)?;
        match entry.get_password() {
            Ok(v) => Ok(Some(v)),
            Err(keyring::Error::NoEntry) => Ok(None),
            Err(e) => Err(keyring_error(e)),
        }
    }
    fn set(&self, account: &str, value: &str) -> Result<(), (bool, String)> {
        keyring::Entry::new(SERVICE, account).and_then(|e| e.set_password(value)).map_err(keyring_error)
    }
    fn delete(&self, account: &str) -> Result<(), (bool, String)> {
        match keyring::Entry::new(SERVICE, account).and_then(|e| e.delete_credential()) {
            Ok(()) | Err(keyring::Error::NoEntry) => Ok(()),
            Err(e) => Err(keyring_error(e)),
        }
    }
}

/// The broker: which token belongs to which site, and where the secrets are kept.
pub struct Broker {
    pub port: u16,
    tokens: Mutex<HashMap<String, String>>,
    store: Box<dyn Store>,
}

impl Broker {
    /// Listens on 127.0.0.1 (a port the OS picks) and answers in background threads.
    pub fn start(store: Box<dyn Store>) -> Result<Arc<Self>, String> {
        let listener = TcpListener::bind("127.0.0.1:0").map_err(|e| e.to_string())?;
        let port = listener.local_addr().map_err(|e| e.to_string())?.port();
        let broker = Arc::new(Broker { port, tokens: Mutex::new(HashMap::new()), store });
        let b = broker.clone();
        std::thread::spawn(move || {
            for conn in listener.incoming().flatten() {
                let b = b.clone();
                std::thread::spawn(move || b.serve(conn));
            }
        });
        Ok(broker)
    }

    /// A new token for one site window's PHP server. Forgotten again when the window closes.
    pub fn token_for(&self, site_id: &str) -> String {
        let token = crate::php::new_key();
        self.tokens.lock().unwrap().insert(token.clone(), site_id.to_string());
        token
    }

    pub fn forget(&self, token: &str) {
        self.tokens.lock().unwrap().remove(token);
    }

    fn serve(&self, mut conn: TcpStream) {
        let _ = conn.set_read_timeout(Some(Duration::from_secs(5)));
        let mut line = String::new();
        if BufReader::new((&conn).take(MAX_LINE)).read_line(&mut line).is_err() {
            return;
        }
        let answer = self.answer(&line);
        let _ = conn.write_all(format!("{answer}\n").as_bytes());
    }

    /// One request: {"token", "op": "get"|"set"|"delete", "name", "value"?} → {"ok", "value"?, "error"?, "unavailable"?}
    pub fn answer(&self, line: &str) -> Value {
        let req: Value = match serde_json::from_str(line.trim()) {
            Ok(v) => v,
            Err(_) => return json!({ "ok": false, "error": "Not a request." }),
        };
        let token = req["token"].as_str().unwrap_or("");
        let site = match self.tokens.lock().unwrap().get(token) {
            Some(s) if !token.is_empty() => s.clone(),
            _ => return json!({ "ok": false, "error": "Unknown token." }),
        };
        let name = req["name"].as_str().unwrap_or("");
        if !valid_name(name) {
            return json!({ "ok": false, "error": "A secret name is 1-64 characters: a-z, 0-9, dot, dash, underscore." });
        }
        let account = format!("{site}:{name}");
        let result = match req["op"].as_str().unwrap_or("") {
            "get" => self.store.get(&account).map(|v| json!({ "ok": true, "value": v })),
            "set" => match req["value"].as_str() {
                Some(v) if v.len() <= MAX_VALUE => self.store.set(&account, v).map(|_| json!({ "ok": true })),
                _ => return json!({ "ok": false, "error": "The value must be text of at most 16 KB." }),
            },
            "delete" => self.store.delete(&account).map(|_| json!({ "ok": true })),
            _ => return json!({ "ok": false, "error": "Unknown operation." }),
        };
        result.unwrap_or_else(|(unavailable, error)| json!({ "ok": false, "unavailable": unavailable, "error": error }))
    }
}

pub fn valid_name(name: &str) -> bool {
    !name.is_empty() && name.len() <= 64 && name.bytes().all(|b| matches!(b, b'a'..=b'z' | b'0'..=b'9' | b'.' | b'-' | b'_'))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[derive(Default)]
    struct Memory(Mutex<HashMap<String, String>>);
    impl Store for Memory {
        fn get(&self, a: &str) -> Result<Option<String>, (bool, String)> {
            Ok(self.0.lock().unwrap().get(a).cloned())
        }
        fn set(&self, a: &str, v: &str) -> Result<(), (bool, String)> {
            self.0.lock().unwrap().insert(a.into(), v.into());
            Ok(())
        }
        fn delete(&self, a: &str) -> Result<(), (bool, String)> {
            self.0.lock().unwrap().remove(a);
            Ok(())
        }
    }

    fn ask(b: &Broker, req: Value) -> Value {
        b.answer(&req.to_string())
    }

    #[test]
    fn each_token_reaches_only_its_own_site() {
        let b = Broker::start(Box::new(Memory::default())).unwrap();
        let one = b.token_for("site-one");
        let two = b.token_for("site-two");
        assert_eq!(ask(&b, json!({"token": one, "op": "set", "name": "ftp.password", "value": "s3cret"}))["ok"], true);
        assert_eq!(ask(&b, json!({"token": one, "op": "get", "name": "ftp.password"}))["value"], "s3cret");
        assert_eq!(ask(&b, json!({"token": two, "op": "get", "name": "ftp.password"}))["value"], Value::Null);
        assert_eq!(ask(&b, json!({"token": "nope", "op": "get", "name": "ftp.password"}))["ok"], false);
        assert_eq!(ask(&b, json!({"token": "", "op": "get", "name": "ftp.password"}))["ok"], false);
        b.forget(&one);
        assert_eq!(ask(&b, json!({"token": one, "op": "get", "name": "ftp.password"}))["ok"], false);
        let again = b.token_for("site-one");
        assert_eq!(ask(&b, json!({"token": again, "op": "delete", "name": "ftp.password"}))["ok"], true);
        assert_eq!(ask(&b, json!({"token": again, "op": "get", "name": "ftp.password"}))["value"], Value::Null);
    }

    #[test]
    fn names_and_values_are_checked() {
        let b = Broker::start(Box::new(Memory::default())).unwrap();
        let t = b.token_for("s");
        for bad in ["", "A", "a:b", "a/b", "../x", &"x".repeat(65)] {
            assert_eq!(ask(&b, json!({"token": t, "op": "get", "name": bad}))["ok"], false, "{bad}");
        }
        assert_eq!(ask(&b, json!({"token": t, "op": "set", "name": "x", "value": "v".repeat(16 * 1024 + 1)}))["ok"], false);
        assert_eq!(ask(&b, json!({"token": t, "op": "rename", "name": "x"}))["ok"], false);
        assert_eq!(b.answer("not json")["ok"], false);
    }

    #[test]
    fn answers_over_loopback() {
        let b = Broker::start(Box::new(Memory::default())).unwrap();
        let t = b.token_for("s");
        let mut c = TcpStream::connect(("127.0.0.1", b.port)).unwrap();
        c.write_all(format!("{}\n", json!({"token": t, "op": "set", "name": "k", "value": "v"})).as_bytes()).unwrap();
        let mut out = String::new();
        BufReader::new(c).read_line(&mut out).unwrap();
        assert_eq!(serde_json::from_str::<Value>(&out).unwrap()["ok"], true);
    }
}
