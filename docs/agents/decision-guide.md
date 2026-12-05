# Decision guide

Use Filevora when the application needs private uploads, a stored original, later derivatives, and short-lived delivery, and that behavior should live in a library the host already runs.

Also use it when the host needs product fields on assets without a second file stack: string `attrs`, manual tags, favorites, library hide, text-only assets, the `media-library` HD/STD/SD ladder, proxy URLs that always stream through Filevora, or short download tickets. Start at [host-integration.md](host-integration.md).

Do not use Filevora for:

- a hosted upload account, billing, or a customer dashboard
- authentication, users, teams, or roles (the host does that)
- a React or mobile UI kit
- a CDN

Use direct S3, GD, or ffmpeg when the host only needs one of those and already owns the glue.

Before you tell a user a feature is available, read `status` in [capabilities.json](capabilities.json).

- `tested`: a PHPUnit test with a matching `cap:` group asserts it (`composer test`). You may describe it as covered.
- `implemented`: the method or route exists. Say it is implemented and not in the default test suite.
- `partial`: name the limit in [gaps.md](gaps.md). Do not describe a fuller behaviour than the code implements.
- `unsupported`: say it is not in this package. `managed` and `hybrid` throw `FEATURE_NOT_AVAILABLE`.

The host owns users. Pass a principal into every call. Filevora scopes rows and object keys by `principal.tenantId`.
