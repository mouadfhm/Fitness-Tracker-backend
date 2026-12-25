# Deploying the backend

Production runs on the Oracle server with Docker Compose, in
`/opt/stacks/apps/fitness`: the compose file there, this repository checked out
in `src/` and mounted into the containers at `/var/www`, and the containers
`fitness-app`, `fitness-scheduler` and `fitness-nginx`.

## Automatic deploys

`.github/workflows/deploy.yml` runs the tests on every push to `main`, then
connects over SSH, pulls `main` in `src/` and runs [`deploy.sh`](deploy.sh). It
can also be started by hand from the Actions tab. Until the secrets below exist
it deploys nothing and says so in the run.

One-time setup, on the server:

1. Make a key pair just for deploys and allow it to log in:
   `ssh-keygen -t ed25519 -N '' -f ~/deploy_key && cat ~/deploy_key.pub >> ~/.ssh/authorized_keys`
2. Print the host key line for the next step: `ssh-keyscan -t ed25519 localhost`
   (replace `localhost` at the start of the line with the server's public address).

Then in GitHub, Settings > Secrets and variables > Actions:

| Secret | Value |
|---|---|
| `DEPLOY_SSH_HOST` | the server's public address |
| `DEPLOY_SSH_USER` | the login user, e.g. `ubuntu` (must be able to run `docker`) |
| `DEPLOY_SSH_KEY` | the contents of `~/deploy_key` (then delete that file) |
| `DEPLOY_SSH_KNOWN_HOSTS` | the host key line from step 2 |

If the stack lives somewhere else, add a repository variable `DEPLOY_PATH`.

If the compose file builds `fitness-app` from its own Dockerfile rather than
`src/Dockerfile`, apply the same changes there: `FROM php:8.4-fpm` and the
`default-mysql-client` package.

## Retiring the homelab box

Merges used to deploy to the old homelab server through a self-hosted runner.
That box may still hold a copy of the user database, including accounts deleted
since, so once production is confirmed on Oracle:

1. `cd /srv/homelab && docker compose down -v` (`-v` also deletes its database volume)
2. Delete `/srv/homelab/Fitness-Tracker-backend`, any `.sql` or `.sql.gz` dumps,
   and the runner folder `/srv/homelab/actions-runner`
3. Remove the runner in GitHub: Settings > Actions > Runners

## Database backups

`php artisan db:backup` runs every night at 02:45 UTC in the scheduler
container: it dumps the database with `mysqldump`, gzips it and writes it to
the disk named by `BACKUP_DISK`, then deletes backups older than
`BACKUP_KEEP_DAYS` (14 by default). Until `BACKUP_DISK` is set, the dumps stay
in `storage/app/private/backups` on the server itself, which protects against
mistakes but not against losing the server.

To keep them off the server, create a bucket in Oracle Object Storage (free
tier: 20 GB) or any S3-compatible storage, then add to the server's `.env`:

```
BACKUP_DISK=s3
AWS_ACCESS_KEY_ID=...          # Oracle: Profile > Customer secret keys
AWS_SECRET_ACCESS_KEY=...
AWS_DEFAULT_REGION=eu-frankfurt-1
AWS_BUCKET=fitness-backups
AWS_ENDPOINT=https://<namespace>.compat.objectstorage.eu-frankfurt-1.oraclecloud.com
AWS_USE_PATH_STYLE_ENDPOINT=true
```

Check it with `docker exec fitness-app php artisan db:backup`, and restore one
into a scratch database once to know the backups work:

```
gunzip -c fitness-YYYYMMDD-HHMMSS.sql.gz | mysql -u root -p scratch_db
```
