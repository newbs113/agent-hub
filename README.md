# Agent Hub

One workspace for many AI agents. Free Android app v2.1.1 (native Java) + PHP/MySQL backend + web prototype.

- `android/` — native APK source (package `com.agenthub.app`), Plus Jakarta Sans, no WebView
- `backend/` — PHP API + GitHub/Google/Claude OAuth. Copy `config.example.php` to `config.php` on your server and fill your own secrets there. Never commit `config.php`.
- `frontend/` — web prototype served by the backend host

Domain: https://agent-hub.biz.id

Note: binary assets (Plus Jakarta Sans TTF, app icon PNG) are not in this repo snapshot; add your own under `android/assets/` and `android/res/` before building. Signing keystore/password are never committed.
