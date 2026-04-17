## Summary

Describe what this PR changes and why.

## Scope

- [ ] Backend (PHP/API)
- [ ] Frontend (JS/UI)
- [ ] Database schema/migration
- [ ] Infrastructure/deployment
- [ ] Documentation only

## Linked Work

Issue/Task: <!-- e.g. #123 -->

## Validation

- [ ] Tested locally (describe briefly below)
- [ ] No PHP syntax errors in touched files
- [ ] Permission checks validated for protected actions
- [ ] API responses follow existing success/error patterns
- [ ] No secrets/credentials added

### Test Notes

<!-- Add exact commands, routes, or scenarios verified -->

## Database & Migration Checklist

- [ ] No schema changes
- [ ] Schema changes included
- [ ] Forward migration added in `migrations/` or `saas/migrations/`
- [ ] Rollback migration added
- [ ] Migration tested on representative data

## Security Checklist

- [ ] Uses prepared statements for SQL
- [ ] Validates and sanitizes request input
- [ ] Enforces auth + action_permission_map checks
- [ ] Avoids exposing internal errors to clients

## Screenshots / API Samples

<!-- Optional: UI screenshots or request/response examples -->

## Deployment Notes

<!-- Required for behavior-affecting changes -->

- [ ] No special deploy steps
- [ ] Manual steps required (describe)

## Reviewer Focus

Call out risk areas or files that need deeper review.
