# Gitwebhook for automatic Deployments on your Server

## Overview

Gitwebhook receives push webhooks from GitHub or Bitbucket Cloud, verifies their signature and deploys the pushed branch into a directory on the same server. After every deployment the working tree matches the remote branch exactly.

- Supports GitHub and Bitbucket Cloud, every request is verified with HMAC-SHA256
- The working tree always matches the remote branch: local changes are discarded, untracked files can optionally be removed as well
- Several deployment targets per repository (e.g. `master` → production, `develop` → staging)
- Answers the webhook immediately and deploys afterwards, parallel pushes are queued
- Locks an IP after repeated failed requests
- Mail notifications with commit range, author and git output, plus monthly log files
- Optional: Git data outside the web root, a dedicated deploy key per project, running git as another Linux user

## Requirements

- PHP 7.4 or newer, `proc_open()` must not be disabled (`disable_functions`)
- `git` on the server
- The gitwebhook and the deployment directory have to be on the same server, and the PHP user needs write access to the deployment directory (see `linux_user` otherwise)
- Apache for the bundled `.htaccess` files (for nginx see [Security](#security))

## Installation

### 1. Install the gitwebhook on your server

The gitwebhook has to be reachable from the web, e.g. in your website folder or on a subdomain:

```
cd /var/www/example.com/httpdocs
git clone https://github.com/Teisi/gitwebhook.git && cd gitwebhook
```

### 2. Create the configuration

Create a long random secret first, you need it for the config and for the webhook on GitHub / Bitbucket:

```
openssl rand -hex 32
```

**Option A (recommended): config outside of the gitwebhook directory**

The gitwebhook looks for `../env/gitwebhook_config.json` (relative to the gitwebhook directory) first:

```
mkdir -p ../env
cp configs/config_example.json ../env/gitwebhook_config.json
chmod 600 ../env/gitwebhook_config.json
```

If `../env` is inside your web root (in the example above it would be `httpdocs/env`), protect it from web access:

```
cp configs/.htaccess ../env/.htaccess
```

**Option B: config inside the gitwebhook directory**

```
cp configs/config_example.json configs/config.json
chmod 600 configs/config.json
```

`configs/` is protected by its `.htaccess` (Apache only).

*(Note: `chmod 600` only works if PHP runs as the owner of the file, which is the usual case on shared hosting. Otherwise make the file readable for the PHP user, e.g. via its group.)*

Then copy the htaccess for the gitwebhook directory:

```
cp .htaccess_example .htaccess
```

*(Note: If you are a Bitbucket user, edit the `.htaccess` and uncomment the Bitbucket user block.)*

Finally fill out the config, see [Configuration](#configuration):

```
vim ../env/gitwebhook_config.json
```

### 3. Set up a deploy key

Generate a key without a passphrase for the user that runs PHP:

```
ssh-keygen -t ed25519 -N "" -C "gitwebhook@example.com" -f ~/.ssh/gitwebhook_example
```

Set `"ssh_key"` in the config to the private key (e.g. `/var/www/example.com/.ssh/gitwebhook_example`). If you leave `ssh_key` empty, the default key of the PHP user (e.g. `~/.ssh/id_ed25519`) is used.

*(Note: When you do the setup as admin / root for another user, save the key in the home directory of that user or another directory outside the web root, then `chown` it to the web user and `chmod 600` the private key.)*

Add the public key (`cat ~/.ssh/gitwebhook_example.pub`) to your repository:

- **GitHub:** Repository → Settings → Deploy keys → Add deploy key (read access is enough). A GitHub deploy key only works for one repository, so use a separate key (and `ssh_key`) per repository.
- **Bitbucket:** Repository settings → Access keys → Add key. An access key can be added to several repositories.

Further reading:<br>
[GitHub - Managing deploy keys](https://docs.github.com/en/authentication/connecting-to-github-with-ssh/managing-deploy-keys)<br>
[Bitbucket - Set up repository access keys](https://support.atlassian.com/bitbucket-cloud/docs/set-up-repository-access-keys-on-linux/)

### 4. Add the host keys & test the connection

Add the GitHub and Bitbucket host keys to the known hosts of the PHP user (if not already done) and compare the fingerprints with the ones published by GitHub / Bitbucket:

```
ssh-keyscan github.com bitbucket.org >> ~/.ssh/known_hosts
```

*(Note: If `ssh_key` is set, unknown host keys are accepted automatically on the first connection. Adding them manually is still recommended.)*

Test the connection with the deploy key:

```
ssh -i ~/.ssh/gitwebhook_example -T git@github.com
```

or

```
ssh -i ~/.ssh/gitwebhook_example -T git@bitbucket.org
```

*(Note: When you do the setup as admin / root for another user, test with `sudo -u <webuser> ssh -i <path/to/key> -T git@github.com`.)*

### 5. Create the webhook

**On GitHub:**

1. Go to your repository → Settings → Webhooks → Add webhook
2. Payload URL: `https://<example.com>/gitwebhook/index.php`
3. Content type: `application/json` (`application/x-www-form-urlencoded` works as well)
4. Secret: the secret from your config
5. Keep SSL verification enabled and select "Just the push event."
6. Click "Add webhook"

GitHub sends a `ping` right away. Under "Recent Deliveries" it should show `200` with the response `pong`.

**On Bitbucket:**

1. Go to your repository → Repository settings → Webhooks → Add webhook
2. Title: a name of your choice
3. URL: `https://<example.com>/gitwebhook/index.php`
4. Secret: the secret from your config (required, the old `?bitbucket_secret=` URL parameter is no longer supported)
5. Triggers: Repository push
6. Click "Save"

### 6. Test it

Push a commit to the configured branch. The webhook should answer with `202 Deployment started`, and the code on your server should change a few seconds later. You'll get a notification mail (if configured) and an entry in the log file.

## Configuration

The config is a JSON object with one entry per deployment target. The key of an entry is the project name, which is used in mails, logs and for `?project=`.

```json
{
	"example.com": {
		"git_repository": "git@github.com:<username>/<repository>.git",
		"git_branch": "master",
		"git_secret": "<long random string>",
		"deployDir": "/var/www/example.com/httpdocs",
		"git_dir": "/var/www/example.com/git-data",
		"git_clean": "0",
		"ssh_key": "/var/www/example.com/.ssh/gitwebhook_example",
		"mail": "mail@example.com",
		"mailSubject": "Gitwebhook - {{subject}}",
		"linux_user": "",
		"debug": "0"
	}
}
```

| Option | Required | Description |
|---|---|---|
| `git_repository` | yes | Clone URL of the repository. Preferably an SSH URL for private repositories. |
| `git_branch` | yes | The branch to deploy. Pushes to other branches are ignored. |
| `git_secret` | yes | The webhook secret. Entries without a secret are ignored (and logged). |
| `deployDir` | yes | Absolute path of the directory to deploy into. It is created if it doesn't exist. |
| `git_dir` | no | Absolute path where the Git data is stored instead of `deployDir/.git`, ideally outside the web root. An existing `.git` directory is moved there on the next deployment. |
| `git_clean` | no | `"1"` also deletes untracked files in `deployDir`. Files listed in `.gitignore` are kept. Default `"0"`. |
| `ssh_key` | no | Absolute path of the private deploy key. Empty = default key of the PHP user. |
| `mail` | no | Address for notifications. Empty or `"false"` disables mails. |
| `mailSubject` | no | Subject template, `{{subject}}` is replaced by the actual subject. Default `Gitwebhook - {{subject}}`. |
| `linux_user` | no | Runs git as this user via `sudo -n -H -u <user>`. Needs a sudoers rule like `www-data ALL=(deploy) NOPASSWD: /usr/bin/git`. This lets the PHP user run any git command as that user, so don't use a privileged user. |
| `debug` | no | `"1"` additionally logs the request headers and the git output of successful deployments. Default `"0"`. |

### Several repositories or targets

Add one entry per target. Several entries may use the same repository, e.g. `master` → production and `develop` → staging. Every entry whose branch was pushed gets deployed.

The gitwebhook finds the matching entries by comparing the repository name from the webhook (`owner/repository`, case-insensitive) with the end of `git_repository`. If that doesn't fit your setup, add `?project=<name>` to the webhook URL to always use one specific entry:

```
https://<example.com>/gitwebhook/index.php?project=example.com
```

*Tip: You can also run the gitwebhook on a different domain (e.g. a subdomain) and deploy to a different location on your server, as long as the PHP user has access rights to it.*

## How a deployment works

For every matching entry the gitwebhook runs:

1. `git init` (only on the first deployment, with `--separate-git-dir` if `git_dir` is set)
2. `git config remote.origin.url <git_repository>`
3. `git fetch --force origin +refs/heads/<branch>:refs/remotes/origin/<branch>`
4. `git checkout --force -B <branch> origin/<branch>` and `git reset --hard origin/<branch>`
5. `git clean -d --force` (only with `git_clean: "1"`)
6. `git submodule sync` / `git submodule update --init --recursive --force` (only if the repository has submodules)

This means:

- **Local changes to tracked files are discarded.** Don't edit files on the server directly, they'll be overwritten with the next push.
- Untracked files (e.g. uploads) are kept, unless `git_clean` is `"1"`. Files in `.gitignore` are always kept.
- The first deployment also works into a non-empty directory, so a manual clone is not necessary. Existing files that are part of the repository get overwritten.
- If a step fails, the following steps are skipped and the notification mail contains the git output and the exit code.

## Responses

| Status | Meaning |
|---|---|
| `202 Deployment started` | Request is valid, the deployment runs after the response |
| `200 pong` | Ping event received |
| `200 Nothing to deploy for this event` | Valid request, but no entry for the pushed branch (or not a push event) |
| `400` | Unknown sender, invalid payload or unknown repository |
| `401 Invalid signature` | The secret doesn't match |
| `405` | Not a POST request |
| `429` | IP is locked after too many failed requests |
| `500` | Server error, e.g. a broken config file (details in the log) |

## Security

- Every request is verified with HMAC-SHA256 (GitHub: `X-Hub-Signature-256`, Bitbucket: `X-Hub-Signature`).
- **Lock:** After 10 failed requests from one IP within 15 minutes, this IP is blocked for 15 minutes (`429`). Locked requests are neither logged nor mailed, and you get at most one lockdown mail per 15 minutes. A valid request resets the counter. The values can be changed in `index.php` (`lockMaxAttempts`, `lockWindow`). Behind a proxy or CDN all requests come from the same IP, then the lock applies to all requests.
- **Web access:** `logs/` and `tmp/` get a `.htaccess` automatically, `configs/` and `lib/` come with one. nginx ignores `.htaccess` files, so add a rule like this to your server config:

  ```
  location ~ ^/gitwebhook/(configs|lib|logs|tmp)/ { deny all; }
  location ~ /\.git { deny all; }
  ```

- **`.git` in the web root:** If `deployDir` is publicly reachable, your repository (including its history) might be downloadable via `/.git/`. Use `git_dir` to move the Git data out of the web root, and/or block it in the `.htaccess` of your project:

  ```
  RedirectMatch 404 /\.git
  ```

- Mails and logs contain no secrets, credentials in HTTPS URLs are masked.

## Logs

The log is written to `logs/gitwebhook-YYYY-MM.log`, one line per event. Failed requests, failed deployments (including the git output) and config errors are always logged. With `"debug": "1"` the request headers and the git output of successful deployments are logged as well. If the log directory isn't writable, the entries go to the PHP error log.

## Troubleshooting

Look into the webhook section first: on GitHub under Settings → Webhooks → your webhook → "Recent Deliveries", on Bitbucket under Webhooks → "View requests". There you can see the response of the gitwebhook and redeliver a request. Then check the log file and the notification mails.

- **`401 Invalid signature`:** The secret in the config and in the webhook differ, or no secret is set in the webhook.
- **`400 Unknown repository`:** `git_repository` doesn't end with the repository name from the webhook. Use `?project=<name>`.
- **`200 Nothing to deploy`:** The pushed branch doesn't match `git_branch`.
- **`429`:** Too many failed requests from this IP. Check the log for the reason and wait 15 minutes (or delete `tmp/gitwebhook_lock.json`).
- **`202`, but nothing changed:** Check the log / mail for the git output:
  - `Permission denied (publickey)`: The deploy key is missing on GitHub / Bitbucket, or `ssh_key` points to the wrong file.
  - `Host key verification failed`: See step 4.
  - `detected dubious ownership in repository`: The repository belongs to another user than the one running git. Fix the ownership or use `linux_user`.
  - `Permission denied` on files: The PHP user (or `linux_user`) needs write access to `deployDir` and `git_dir`.
  - `sudo: a password is required`: The sudoers rule for `linux_user` is missing.
  - `proc_open() is disabled on this server`: Ask your hoster to enable it.
- **GitHub reports a timeout, but the deployment works:** Some setups (e.g. Apache with mod_php and output compression) can't send the response before the deployment is done. This is harmless.

## Upgrading from the previous version

- The config keys stay the same, `git_dir`, `git_clean` and `ssh_key` are new and optional.
- The `?bitbucket_secret=` URL parameter has been removed. Set the secret in the Bitbucket webhook instead.
- GitHub requests are verified with `X-Hub-Signature-256`, which GitHub sends automatically when a secret is set.
- Entries without `git_secret` are ignored.
- Deployments no longer use `git pull`, local changes on the server are discarded (see [How a deployment works](#how-a-deployment-works)).
- The old lock file `tmp/lock_gitwebhook` and the old per-error log files in `logs/` are no longer used and can be deleted.
