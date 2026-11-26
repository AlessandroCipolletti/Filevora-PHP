# Init

`php bin/filevora init` writes a host stub. It does not install Composer packages, start Docker, or migrate a database.

```bash
php bin/filevora init --framework plain --mode lite
php bin/filevora init --mode stored --database-url 'sqlite://./.files/filevora.sqlite'
php bin/filevora init --profile local-s3
php bin/filevora init --dry-run --json
```

Default directory is `.`. `--framework` accepts `plain`, `laravel`, or `symfony` and is recorded in the JSON result. The generated file is the same plain PHP front controller for every framework. Wiring notes are in [frameworks.md](frameworks.md).

Without `--profile`, the command writes `filevora.php` and `filevora.env.example`. `--profile local-s3` writes `docker-compose.yml` for MinIO and does not write the PHP stub. Any other profile throws `INVALID_CONFIG`.

An existing target without `--force` prints `INIT_EXISTS {path}` on stderr and exits 1. `--dry-run` prints `wrote: []` and does not create files.

Do not run `init` in a repository the user did not ask you to modify.
