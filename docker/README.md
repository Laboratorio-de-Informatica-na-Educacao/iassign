# Containerized Moodle Test Environment

Rootless Podman environment to test `mod_iassign` on **Moodle 4.5 LTS (`v4.5.17`)**, **Moodle 4.4.3 (`v4.4.3`)**, and **Moodle 5.2 (`v5.2.6`)** using **PHP 8.3** and **MariaDB 11.4**.

## Requirements

- Podman (rootless)
- Internet access on the first build to pull `moodlehq/moodle-php-apache:8.3`, `mariadb:11.4`, and clone the official Moodle tag

## Usage

Start Moodle 4.5 LTS (default) on `http://localhost:8080`:

```bash
./docker/moodle-env.sh up 4.5
```

Start Moodle 4.4.3 or Moodle 5.2 on `http://localhost:8080`:

```bash
./docker/moodle-env.sh up 4.4.3
./docker/moodle-env.sh up 5.2
```

Other commands:

- `./docker/moodle-env.sh build [4.5|4.4.3|4.4.7|4.4.8|5.2]` builds the Moodle image explicitly (`4.4.7` and `4.4.8` use `Dockerfile.mdl84907` on Alpine 3.22 with PCRE2 10.46 to reproduce MDL-84907).
- `./docker/moodle-env.sh sync` copies local plugin edits into the running container (used automatically when the host filesystem blocks rootless bind mounts, such as `ntfs3` with ACLs).
- `./docker/moodle-env.sh logs` streams Moodle container logs.
- `./docker/moodle-env.sh cli /var/www/html/admin/cli/checks.php` runs Moodle CLI scripts as `www-data`.
- `./docker/moodle-env.sh down` stops the pod while keeping per-version volumes.
- `./docker/moodle-env.sh reset [4.5|4.4.3|4.4.7|4.4.8|5.2]` clears database and moodledata volumes for a fresh install.

## Default Credentials

- URL: `http://localhost:8080`
- Admin user: `admin`
- Admin password: `Admin@1234`

## Notes

- Each Moodle version keeps its own persistent volumes (`iassign-moodle-db-<ver>` and `iassign-moodle-data-<ver>`), so switching between `4.5` and `4.4.3` preserves both installations.
- To use another port, run `PORT=8081 ./docker/moodle-env.sh up 4.5`.
- To create the mock course "Introdução à Programação Quântica" (Prof. Big Brother) for MDL-84907 backup tests, copy `docker/create-mock-course.php` into the container and run it via PHP CLI. See `docs/experimento-mdl-84907.md`.
- To restore a local `.mbz` course backup from CLI:

```bash
podman cp curso-exportado/<backup>.mbz iassign-moodle-app:/tmp/course.mbz
podman exec iassign-moodle-app chown www-data:www-data /tmp/course.mbz
./docker/moodle-env.sh cli /var/www/html/admin/cli/restore_backup.php --file=/tmp/course.mbz --categoryid=1
```
