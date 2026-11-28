
# Secrets handling

FinSphere handles financial data, so a leaked key or password is a serious incident. **Nothing secret is ever committed or pushed.** Run this checklist before every commit and every push.

## 1. What is a secret (never in git)

| Kind | Examples |
| --- | --- |
| API keys and tokens | GitHub PATs (`ghp_…`, `github_pat_…`), OpenAI/Anthropic keys (`sk-…`), Stripe (`sk_live_…`, `rk_live_…`), AWS (`AKIA…`), Google (`AIza…`), Slack (`xox…`), bank-feed and mail-service keys |
| Passwords | Database, SMTP, admin, demo or test-account passwords with real values |
| Connection strings | `DATABASE_URL=postgres://user:password@host/db`, Redis URLs with passwords |
| Private keys and certificates | `*.pem`, `*.key`, `*.p12`, `*.pfx`, SSH keys, OAuth/JWT signing keys |
| App secrets | Laravel `APP_KEY`, session/encryption keys, webhook signing secrets, cron tokens |
| Credential files | `credentials.json`, service-account JSON, `auth.json`, `.npmrc` / `.netrc` with tokens |
| Real data | Database dumps, exports with customer or financial records, bank statements |
| Personal data | Real customer names, emails, phone numbers, account numbers, IBANs |

## 2. Where things go

| Item | Location | Committed? |
| --- | --- | --- |
| Real secret values (keys, passwords, tokens, private keys) | `secrets/` folder or a local `.env` | **No** (ignored by `.gitignore`) |
| `.env.example` with placeholders (`DB_PASSWORD=change-me`) | Project root | Yes |
| Code, docs, research reports, design decisions | Repository | Yes |
| Names of environment variables (no values) | Docs, `.env.example`, config files | Yes |
| Database dumps, real exports | Outside the project folder | **No** |
| Production secrets | Hosting secret store / password manager | **No** |

Rules for the `secrets/` folder:

- **Do put** real `.env` files, API keys, passwords, private keys, certificates and credential JSON files there.
- **Do not put** code, documentation, `.env.example` templates, or anything teammates need that is not secret.
- **Do not put** real customer data or database dumps there either; keep those outside the project.
- Only `secrets/README.md` is tracked; everything else in the folder is ignored.

## 3. Pre-commit / pre-push checklist

Run these from the repository root (Git Bash or any POSIX shell).

1. **Check what will be committed**

   ```bash
   git status --short
   git diff --cached --name-only
   ```

   Stop if any of these appear: `.env` (not `.env.example`), `secrets/` (other than `README.md`), `*.pem`, `*.key`, `*.p12`, `*.pfx`, `credentials*.json`, `*.sql`, `*.sqlite`, `*.db`.

2. **Confirm ignore rules work**

   ```bash
   git check-ignore -v .env secrets/anything.key 2>/dev/null
   ```

   Every secret path must be reported as ignored.

3. **Scan staged content for secret patterns**

   ```bash
   git diff --cached -U0 | grep -nIE \
     "(AKIA[0-9A-Z]{16}|ghp_[A-Za-z0-9]{36}|github_pat_[A-Za-z0-9_]{20,}|sk-[A-Za-z0-9_-]{20,}|sk_live_|rk_live_|pk_live_|xox[baprs]-|AIza[0-9A-Za-z_-]{35}|-----BEGIN [A-Z ]*PRIVATE KEY|eyJ[A-Za-z0-9_-]{20,}\.[A-Za-z0-9_-]{20,}|(password|passwd|pwd|secret|api[_-]?key|token|client_secret)\s*[:=]\s*['\"]?[^'\" ]{6,}|[a-z]+://[^:/ ]+:[^@/ ]+@)"
   ```

   Any hit must be reviewed. Documentation that only *names* a variable (for example `APP_KEY` or `PASSPORT_PRIVATE_KEY` with no value) is fine. A real value is not.

4. **Scan for personal data**

   ```bash
   git diff --cached -U0 | grep -noIE "[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[a-z]{2,}"
   ```

   Remove real email addresses, phone numbers, IBANs and account numbers. Use `example.com` and fake data in docs and tests.

5. **If a tool like gitleaks is installed, run it too**

   ```bash
   gitleaks protect --staged --redact
   ```

6. Only commit and push when steps 1–5 are clean.

## 4. If a secret was committed or pushed

1. **Revoke or rotate the secret immediately** at the provider. Deleting it from git is not enough: once pushed, assume it is compromised.
2. Remove the file from tracking: `git rm --cached <file>` and add it to `.gitignore`.
3. If it was pushed, rewrite history (`git filter-repo`) only after rotating, and tell everyone who cloned the repository.
4. Record what happened and which keys were rotated.

