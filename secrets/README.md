# secrets/

This folder is for **local secret files only**. Git ignores everything in it except this README, so nothing you put here is uploaded to GitHub.

## Put here

- Real `.env` files for local development (for example `secrets/dev.env`)
- API keys and tokens (GitHub, payment providers, bank feeds, mail services, cloud providers)
- Passwords and database connection strings with real credentials
- Private keys and certificates (`*.pem`, `*.key`, OAuth signing keys)
- Service-account / credentials JSON files
- Webhook signing secrets

## Do NOT put here

- Code, documentation, design notes or research reports (they belong in the repo)
- `.env.example` templates with placeholder values (commit those at the project root)
- Database dumps or real customer/financial data (keep them outside the project entirely)
- Anything a teammate needs to build or run the project that is not secret

## Sharing secrets with the team

Never send secrets through git, chat or email. Use a password manager or a secrets manager, and give each environment its own keys.

The full rules and the pre-push checklist are in `.claude/skills/secrets-check/SKILL.md`.
