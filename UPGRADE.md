# Upgrade guide

## From `rasuvaeff/yii3-webhooks` 3.0.0 to `rasuvaeff/webhooks`

The package was renamed; the code is the same.

1. Upgrade `rasuvaeff/yii3-webhooks` to 3.0.0 first if you are on an older version, and follow its own upgrade notes.
2. Replace the requirement: `composer remove rasuvaeff/yii3-webhooks`, then `composer require rasuvaeff/webhooks`. The new package conflicts with the old one, so every package that still requires `rasuvaeff/yii3-webhooks` has to move in the same update (`rasuvaeff/yii3-webhooks-db`, the outbox bridge).
3. Replace the namespace in application code, configuration and tests. There are no class aliases.

| Before | After |
|---|---|
| `Rasuvaeff\Yii3Webhooks\*` | `Rasuvaeff\Webhooks\*` |

Class names, method signatures, status values and stored data are unchanged: no data migration is needed.
