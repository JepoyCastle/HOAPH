# GitHub Branch Protection Rules Setup Checklist

Go to: **Settings** → **Branches** → **Branch protection rules** → **Add rule** or edit `main`

## Rule Name
Enter rule name: `main`

## ✅ Pull Requests

- [x] Require a pull request before merging
  - Number of required approving reviews: **2** (or 1 minimum)
  - Dismiss stale pull request approvals when new commits are pushed: **✓ Checked**
  - Require review from Code Owners: **✓ Checked** (after `.github/CODEOWNERS` is added)
  - Restrict who can dismiss pull request reviews: **✓ Checked**
  - Allow specified actors to bypass required pull requests: **☐** (leave unchecked)

## ✅ Status Checks

- [x] Require status checks to pass before merging
  - Require branches to be up to date before merging: **✓ Checked**
  - Status checks to require (once CI is set up):
    - `php-lint` (once Actions are configured)
    - `php-tests` (once Actions are configured)
    - `security-scan` (once Actions are configured)

## ✅ Security & History

- [x] Require signed commits: **✓ Checked** (recommended)
- [x] Require conversation resolution before merging: **✓ Checked**
- [x] Require a status check to be passing before merge: **✓ Checked**
- [x] Require branches to be up to date before merging: **✓ Checked**

## ✅ Restrictions

- [x] Include administrators: **✓ Checked** (enforce for all, including admins)
- [x] Restrict who can push to matching branches
  - Restrict pushes that create matching branches:
    - Allow specified actors to bypass push restrictions:
      - Select: Release managers or designated deployable accounts only
- [x] Allow force pushes: **☐ Unchecked** (block all force pushes)
- [x] Allow deletions: **☐ Unchecked** (block branch deletion)

## 💾 Save Rule

Click **Create** or **Update rule**

## Notes

- Add status check names once GitHub Actions workflows are in `.github/workflows/`
- Code Owner enforcement requires `.github/CODEOWNERS` file (now added)
- For initial setup without CI, you can enable checks after Actions are configured
