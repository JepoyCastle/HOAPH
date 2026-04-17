# Branch Protection Recommendations

Apply these settings to `main` in GitHub:

## Required pull request controls

- Require a pull request before merging
- Require at least 1 approval (2 preferred for high-risk changes)
- Dismiss stale approvals when new commits are pushed
- Require review from code owners (once CODEOWNERS is added)
- Require all conversations to be resolved before merging

## Required status checks

- Require status checks to pass before merging
- Require branches to be up to date before merging
- Suggested checks:
  - `php-lint`
  - `php-tests`
  - `security-scan`

## Merge and history controls

- Block force pushes
- Block branch deletion
- Require linear history (recommended)
- Require signed commits (recommended)

## Push restrictions

- Restrict who can push directly to `main` (admins/release maintainers only)
- Enforce rules for administrators

## PR Rules for This Repository

- PR title format: `<type>(<scope>): <summary>`
- Keep PRs focused and small when possible
- Include migration + rollback in same PR for schema changes
- Include test evidence or explicit rationale when tests are skipped
- For permission-sensitive routes, include reviewer notes on auth and authorization checks

## One-time Local Setup

Use the commit template in this repository:

```powershell
git config commit.template .github/commit_template.md
```
