<?php
declare(strict_types=1);

/**
 * Gitwebhook – deploys a branch when GitHub or Bitbucket Cloud sends a push webhook.
 * Requires PHP >= 7.4 with proc_open() enabled.
 *
 * Config: a JSON object, one entry per deployment target, keyed by a project name.
 *
 *   git_repository  (required) clone URL, e.g. git@github.com:user/repo.git
 *   git_branch      (required) branch to deploy
 *   git_secret      (required) webhook secret, use a long random string
 *   deployDir       (required) absolute path of the working tree
 *   git_dir         (optional) absolute path for the Git data outside the web root;
 *                              an existing .git directory is moved there automatically
 *   git_clean       (optional) "1" = also delete untracked files (git clean -fd),
 *                              files listed in .gitignore are kept
 *   ssh_key         (optional) absolute path of a deploy key
 *   linux_user      (optional) run git as this user via "sudo -n -H -u <user>"
 *   mail            (optional) notification address, "" or "false" disables mails
 *   mailSubject     (optional) subject template, {{subject}} is replaced
 *   debug           (optional) "1" = log request headers and the full git output
 *
 * Several entries may use the same repository (e.g. master -> production,
 * develop -> staging). Every entry whose branch was pushed gets deployed.
 * The webhook URL may carry ?project=<name> to select one entry explicitly.
 *
 * A deployment always makes the working tree match the remote branch exactly:
 * local changes to tracked files are discarded.
 */
class Gitwebhook {
    private const DEFAULT_MAIL_SUBJECT = 'Gitwebhook - {{subject}}';

    private const HTACCESS_DENY = "# Created by Gitwebhook: no web access to this directory\n"
        . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n";

    /** @var array<string, array<string, mixed>> */
    private array $projects = [];

    /** @var string[] */
    private array $configErrors = [];

    private array $server;
    private string $body;
    private array $query;

    private string $logDir;
    private string $tmpDir;
    private int $lockMaxAttempts;
    private int $lockWindow;

    private string $clientIp;
    private string $currentUser;

    // setup

    public static function fromGlobals(array $config, array $options = []): self {
        return new self($config, $_SERVER, (string) file_get_contents('php://input'), $_GET, $options);
    }

    public function __construct(array $config, array $server, string $body, array $query = [], array $options = []) {
        $this->server = $server;
        $this->body = $body;
        $this->query = $query;

        $baseDir = dirname(__DIR__);
        $this->logDir = rtrim((string) ($options['logDir'] ?? $baseDir . '/logs'), '/');
        $this->tmpDir = rtrim((string) ($options['tmpDir'] ?? $baseDir . '/tmp'), '/');
        $this->lockMaxAttempts = max(1, (int) ($options['lockMaxAttempts'] ?? 10));
        $this->lockWindow = max(60, (int) ($options['lockWindow'] ?? 900));

        $this->clientIp = (string) ($server['REMOTE_ADDR'] ?? 'unknown');
        $this->currentUser = self::detectCurrentUser();

        foreach ($config as $name => $entry) {
            try {
                $this->projects[(string) $name] = $this->normalizeProject((string) $name, $entry);
            } catch (InvalidArgumentException $e) {
                $this->configErrors[] = "{$name}: " . $e->getMessage();
            }
        }
    }

    /**
     * For errors outside run(), e.g. a broken config file.
     */
    public static function logFatal(string $logDir, string $message): void {
        $line = '[' . date('Y-m-d H:i:s') . '] FATAL ' . $message;
        error_log('[Gitwebhook] ' . $line);

        try {
            $logDir = rtrim($logDir, '/');
            self::ensureDir($logDir);
            $file = $logDir . '/gitwebhook-' . date('Y-m') . '.log';
            self::guard("Cannot write {$file}", static fn() => file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX));
        } catch (Throwable $e) {
            error_log('[Gitwebhook] ' . $e->getMessage());
        }
    }

    // main flow

    public function run(): void {
        ignore_user_abort(true);

        if (strtoupper((string) ($this->server['REQUEST_METHOD'] ?? '')) !== 'POST') {
            $this->respond(405, 'Method not allowed', ['Allow: POST']);
            return;
        }

        foreach ($this->configErrors as $error) {
            $this->log('ERROR', 'Config entry skipped', ['reason' => $error]);
        }

        // Locked IPs are answered before any further work (no logging, no mails)
        $retryAfter = $this->lockedFor();
        if ($retryAfter > 0) {
            $this->respond(429, 'Too many failed attempts, please try again later', ['Retry-After: ' . $retryAfter]);
            return;
        }

        $request = $this->detectProvider();
        if ($request === null) {
            $this->reject(400, 'Unknown webhook sender', 'Request without GitHub or Bitbucket event header');
            return;
        }

        $payload = $this->parsePayload();
        if ($payload === null) {
            $this->reject(400, 'Invalid payload', 'Payload is not valid JSON', ['event' => $request['event']]);
            return;
        }

        $candidates = $this->findProjects($payload);
        if ($candidates === []) {
            $this->reject(400, 'Unknown repository', 'No project matches the request', [
                'repository' => substr(self::payloadRepository($payload), 0, 200),
                'project'    => is_string($this->query['project'] ?? null) ? substr($this->query['project'], 0, 200) : null,
            ]);
            return;
        }

        $verified = array_values(array_filter(
            $candidates,
            fn(array $project): bool => $this->verifySignature($request['signature'], $project['secret'])
        ));
        if ($verified === []) {
            $this->reject(401, 'Invalid signature', 'Signature check failed', [
                'provider' => $request['provider'],
                'projects' => array_column($candidates, 'name'),
            ]);
            return;
        }

        // From here on the request is authenticated
        $this->clearFailures();

        if (in_array($request['event'], ['ping', 'diagnostics:ping'], true)) {
            $this->log('INFO', 'Ping received', ['projects' => array_column($verified, 'name')]);
            $this->respond(200, 'pong');
            return;
        }

        $branches = self::pushedBranches($request['provider'], $request['event'], $payload);
        $targets = array_values(array_filter(
            $verified,
            static fn(array $project): bool => in_array($project['branch'], $branches, true)
        ));

        if (array_filter($verified, static fn(array $project): bool => $project['debug']) !== []) {
            $this->log('DEBUG', 'Authenticated request', [
                'provider' => $request['provider'],
                'event'    => $request['event'],
                'branches' => $branches,
                'targets'  => array_column($targets, 'name'),
                'headers'  => $this->requestHeaders(),
            ]);
        }

        if ($targets === []) {
            $this->respond(200, 'Nothing to deploy for this event');
            return;
        }

        // Answer the sender right away (GitHub waits only ~10 seconds), then deploy
        $this->respond(202, 'Deployment started', [], true);

        $meta = [
            'event'    => $request['event'],
            'delivery' => $request['delivery'] !== '' ? $request['delivery'] : '-',
            'pusher'   => self::pusher($payload),
        ];
        foreach ($targets as $project) {
            $this->deploy($project, $meta);
        }
    }

    // request parsing & validation

    private function detectProvider(): ?array {
        $s = $this->server;

        if (isset($s['HTTP_X_GITHUB_EVENT'])) {
            return [
                'provider'  => 'github',
                'event'     => (string) $s['HTTP_X_GITHUB_EVENT'],
                'delivery'  => (string) ($s['HTTP_X_GITHUB_DELIVERY'] ?? ''),
                'signature' => (string) ($s['HTTP_X_HUB_SIGNATURE_256'] ?? ''),
            ];
        }

        if (isset($s['HTTP_X_EVENT_KEY'])) {
            return [
                'provider'  => 'bitbucket',
                'event'     => (string) $s['HTTP_X_EVENT_KEY'],
                'delivery'  => (string) ($s['HTTP_X_REQUEST_UUID'] ?? ''),
                'signature' => (string) ($s['HTTP_X_HUB_SIGNATURE'] ?? ''),
            ];
        }

        return null;
    }

    private function parsePayload(): ?array {
        $json = $this->body;

        // GitHub can also send the JSON as form field "payload"
        $contentType = strtolower((string) ($this->server['CONTENT_TYPE'] ?? $this->server['HTTP_CONTENT_TYPE'] ?? ''));
        if (strpos($contentType, 'application/x-www-form-urlencoded') === 0) {
            parse_str($this->body, $form);
            $json = is_string($form['payload'] ?? null) ? $form['payload'] : '';
        }

        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    private function findProjects(array $payload): array {
        $requested = $this->query['project'] ?? null;
        if (is_string($requested) && $requested !== '') {
            return isset($this->projects[$requested]) ? [$this->projects[$requested]] : [];
        }

        $slug = self::repoSlug(self::payloadRepository($payload));
        if ($slug === '') {
            return [];
        }

        return array_values(array_filter(
            $this->projects,
            static fn(array $project): bool => $project['slug'] === $slug
        ));
    }

    private function verifySignature(string $header, string $secret): bool {
        if ($header === '' || $secret === '') {
            return false;
        }

        [$algo, $signature] = array_pad(explode('=', trim($header), 2), 2, '');
        if (strtolower($algo) !== 'sha256') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $this->body, $secret), strtolower($signature));
    }

    /** @return string[] names of the branches updated by this push */
    private static function pushedBranches(string $provider, string $event, array $payload): array {
        $branches = [];

        if ($provider === 'github' && $event === 'push') {
            $ref = $payload['ref'] ?? '';
            if (is_string($ref) && strpos($ref, 'refs/heads/') === 0 && empty($payload['deleted'])) {
                $branches[] = substr($ref, strlen('refs/heads/'));
            }
        }

        if ($provider === 'bitbucket' && $event === 'repo:push') {
            $changes = $payload['push']['changes'] ?? [];
            foreach (is_array($changes) ? $changes : [] as $change) {
                $new = is_array($change) ? ($change['new'] ?? null) : null; // null = branch deleted
                if (is_array($new) && ($new['type'] ?? '') === 'branch' && is_string($new['name'] ?? null)) {
                    $branches[] = $new['name'];
                }
            }
        }

        return array_values(array_unique($branches));
    }

    private static function payloadRepository(array $payload): string {
        $name = $payload['repository']['full_name'] ?? '';

        return is_string($name) ? $name : '';
    }

    private static function pusher(array $payload): string {
        foreach ([['pusher', 'name'], ['sender', 'login'], ['actor', 'display_name'], ['actor', 'nickname']] as [$a, $b]) {
            $value = $payload[$a][$b] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return '-';
    }

    /**
     * "git@github.com:User/Repo.git", "https://bitbucket.org/user/repo" and "user/repo"
     * all become "user/repo", so the config can be compared exactly with the payload.
     */
    private static function repoSlug(string $repository): string {
        $repository = (string) preg_replace('~\.git/*$~', '', strtolower(trim($repository)));
        $parts = preg_split('~[/:]+~', $repository, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return count($parts) >= 2 ? implode('/', array_slice($parts, -2)) : '';
    }

    private function requestHeaders(): array {
        $headers = [];
        foreach ($this->server as $key => $value) {
            if (is_string($key) && strpos($key, 'HTTP_') === 0 && !in_array($key, ['HTTP_COOKIE', 'HTTP_AUTHORIZATION'], true)) {
                $headers[str_replace('_', '-', substr($key, 5))] = is_scalar($value) ? substr((string) $value, 0, 300) : '';
            }
        }

        return $headers;
    }

    // ------------------------------------------------------------------ deployment

    private function deploy(array $project, array $meta): void {
        $output = [];
        $before = '-';
        $after = '-';
        $ok = false;

        try {
            $lock = $this->acquireDeployLock($project);
            try {
                // git init --separate-git-dir needs an existing parent directory
                $gitDirParent = dirname($project['gitDir']);
                if ($project['gitDir'] !== '' && !$project['useSudo'] && !is_dir($gitDirParent)) {
                    self::guard("Cannot create {$gitDirParent}", static fn() => mkdir($gitDirParent, 0750, true));
                }

                $before = $this->currentCommit($project);
                $ok = $this->runSteps($project, $this->deploySteps($project), $output);

                if ($ok && is_file($project['deployDir'] . '/.gitmodules')) {
                    $dir = $project['deployDir'];
                    $ok = $this->runSteps($project, [
                        ['-C', $dir, 'submodule', 'sync', '--recursive'],
                        ['-C', $dir, 'submodule', 'update', '--init', '--recursive', '--force'],
                    ], $output);
                }

                $after = $this->currentCommit($project);
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } catch (Throwable $e) {
            $ok = false;
            $output[] = 'Exception: ' . $e->getMessage();
        }

        $gitOutput = implode("\n\n", $output);

        $this->log($ok ? 'INFO' : 'ERROR', $ok ? 'Deployment successful' : 'Deployment failed', array_filter([
            'project'  => $project['name'],
            'branch'   => $project['branch'],
            'commit'   => "{$before} -> {$after}",
            'delivery' => $meta['delivery'],
            'output'   => (!$ok || $project['debug']) ? substr($gitOutput, 0, 8000) : null,
        ], static fn($value): bool => $value !== null));

        $subject = $ok
            ? "Successful: {$project['branch']} deployed to {$project['name']}"
            : "Error: Deployment of {$project['branch']} to {$project['name']} failed";

        $this->sendMail($project, $subject, implode("\n", [
            'Project:    ' . $project['name'],
            'Repository: ' . $this->mask($project['repository']),
            'Branch:     ' . $project['branch'],
            'Commit:     ' . "{$before} -> {$after}",
            'Pushed by:  ' . $meta['pusher'],
            'Event:      ' . $meta['event'],
            'Delivery:   ' . $meta['delivery'],
            '',
            'Git output:',
            $gitOutput,
        ]));
    }

    /**
     * Fetch the branch and force the working tree to the remote state.
     * Works for a first deployment (also into a non-empty directory) and for updates.
     */
    private function deploySteps(array $project): array {
        $dir = $project['deployDir'];
        $branch = $project['branch'];
        $remoteRef = 'refs/remotes/origin/' . $branch;
        $dotGit = $dir . '/.git';
        $steps = [];

        if (!file_exists($dotGit)) {
            $steps[] = $project['gitDir'] !== ''
                ? ['init', '--quiet', '--separate-git-dir=' . $project['gitDir'], $dir]
                : ['init', '--quiet', $dir];
        } elseif ($project['gitDir'] !== '' && is_dir($dotGit)) {
            // Re-initialising with --separate-git-dir moves the existing .git directory out of the web root
            $steps[] = ['init', '--quiet', '--separate-git-dir=' . $project['gitDir'], $dir];
        }

        $steps[] = ['-C', $dir, 'config', 'remote.origin.url', $project['repository']];
        $steps[] = ['-C', $dir, 'fetch', '--force', 'origin', "+refs/heads/{$branch}:{$remoteRef}"];
        $steps[] = ['-C', $dir, 'checkout', '--force', '-B', $branch, $remoteRef];
        $steps[] = ['-C', $dir, 'reset', '--hard', $remoteRef];

        if ($project['clean']) {
            $steps[] = ['-C', $dir, 'clean', '-d', '--force'];
        }

        return $steps;
    }

    private function runSteps(array $project, array $steps, array &$output): bool {
        foreach ($steps as $args) {
            [$exitCode, $text, $commandLine] = $this->git($project, $args);

            $entry = '$ ' . $commandLine;
            if ($text !== '') {
                $entry .= "\n" . $text;
            }

            if ($exitCode !== 0) {
                $entry .= "\n[exit code {$exitCode}]";
            }
            $output[] = $this->mask($entry);

            if ($exitCode !== 0) {
                return false;
            }
        }

        return true;
    }

    private function currentCommit(array $project): string {
        [$exitCode, $text] = $this->git($project, ['-C', $project['deployDir'], 'rev-parse', '--short', 'HEAD']);

        return $exitCode === 0 && $text !== '' ? $text : '-';
    }

    /** @return array{0:int, 1:string, 2:string} exit code, output, command line */
    private function git(array $project, array $args): array {
        $command = ['git'];

        if ($project['sshKey'] !== '') {
            $command[] = '-c';
            $command[] = 'core.sshCommand=ssh -i ' . escapeshellarg($project['sshKey'])
                . ' -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=accept-new';
        }

        $command = array_merge($command, $args);

        if ($project['useSudo']) {
            $command = array_merge(['sudo', '-n', '-H', '-u', $project['linuxUser'], '--'], $command);
        }

        return $this->exec($command);
    }

    /** Runs a command without a shell, so no quoting or injection issues. */
    private function exec(array $command): array {
        $commandLine = self::commandLine($command);

        if (!function_exists('proc_open')) {
            return [127, 'proc_open() is disabled on this server', $commandLine];
        }

        $env = getenv();
        $env['PATH'] = $env['PATH'] ?? '/usr/local/bin:/usr/bin:/bin';
        $env['GIT_TERMINAL_PROMPT'] = '0'; // never wait for a password prompt
        $env['LC_ALL'] = 'C';

        $pipes = [];
        try {
            $process = self::guard('Cannot start process', static function () use ($command, $env, &$pipes) {
                return proc_open($command, [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['redirect', 1],
                ], $pipes, null, $env);
            });
        } catch (RuntimeException $e) {
            return [127, $e->getMessage(), $commandLine];
        }

        $text = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), trim($text), $commandLine];
    }

    /** @return resource */
    private function acquireDeployLock(array $project) {
        self::ensureDir($this->tmpDir);
        $file = $this->tmpDir . '/deploy_' . substr(sha1($project['deployDir']), 0, 12) . '.lock';
        $handle = self::guard("Cannot open deploy lock {$file}", static fn() => fopen($file, 'c'));

        // Blocking: a second push waits for the running deployment and then deploys the newest state
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new RuntimeException("Cannot acquire deploy lock {$file}");
        }

        return $handle;
    }

    // lock for failed attempts (per IP)

    private function lockedFor(): int {
        return (int) $this->withLockState(function (array &$state): int {
            return max(0, (int) ($state['ips'][$this->ipKey()]['until'] ?? 0) - time());
        });
    }

    private function registerFailure(): void {
        [$locked, $sendMail] = $this->withLockState(function (array &$state): array {
            $now = time();
            $key = $this->ipKey();
            $entry = $state['ips'][$key] ?? [];

            $count = ($now - (int) ($entry['last'] ?? 0) > $this->lockWindow) ? 1 : (int) ($entry['count'] ?? 0) + 1;
            $locked = $count >= $this->lockMaxAttempts;

            $state['ips'][$key] = $locked
                ? ['count' => 0, 'last' => $now, 'until' => $now + $this->lockWindow]
                : ['count' => $count, 'last' => $now, 'until' => 0];

            // At most one lockdown mail per lock window, no matter how many IPs get locked
            $sendMail = $locked && $now - (int) ($state['lockMailSentAt'] ?? 0) > $this->lockWindow;
            if ($sendMail) {
                $state['lockMailSentAt'] = $now;
            }

            return [$locked, $sendMail];
        });

        if ($locked) {
            $this->log('WARN', 'Too many failed attempts, IP locked', ['minutes' => intdiv($this->lockWindow, 60)]);
        }

        if ($sendMail) {
            $this->notifyLockdown();
        }
    }

    private function clearFailures(): void {
        $this->withLockState(function (array &$state): void {
            unset($state['ips'][$this->ipKey()]);
        });
    }

    /**
     * Reads and writes the lock file atomically.
     */
    private function withLockState(callable $callback) {
        self::ensureDir($this->tmpDir);
        $file = $this->tmpDir . '/gitwebhook_lock.json';
        $handle = self::guard("Cannot open lock file {$file}", static fn() => fopen($file, 'c+'));

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException("Cannot lock {$file}");
            }

            $state = json_decode((string) stream_get_contents($handle), true);
            $state = is_array($state) ? $state : [];
            $state['ips'] = is_array($state['ips'] ?? null) ? $state['ips'] : [];

            $result = $callback($state);
            $this->pruneLockState($state);

            $json = json_encode($state) ?: '{}';
            self::guard(
                "Cannot write lock file {$file}",
                static fn() => ftruncate($handle, 0) && rewind($handle) && fwrite($handle, $json) === strlen($json) && fflush($handle)
            );

            return $result;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function pruneLockState(array &$state): void {
        $now = time();
        foreach ($state['ips'] as $key => $entry) {
            $expired = (int) ($entry['until'] ?? 0) < $now && $now - (int) ($entry['last'] ?? 0) > $this->lockWindow;
            if ($expired) {
                unset($state['ips'][$key]);
            }
        }

        // Keep the file small even if many different IPs send garbage
        if (count($state['ips']) > 5000) {
            uasort($state['ips'], static fn(array $a, array $b): int => ($b['last'] ?? 0) <=> ($a['last'] ?? 0));
            $state['ips'] = array_slice($state['ips'], 0, 5000, true);
        }
    }

    private function ipKey(): string {
        return 'ip_' . substr(hash('sha256', $this->clientIp), 0, 16);
    }

    private function notifyLockdown(): void {
        $minutes = intdiv($this->lockWindow, 60);
        $message = "Gitwebhook received {$this->lockMaxAttempts} failed requests from {$this->clientIp} "
            . "and blocks this IP for {$minutes} minutes.\n\n"
            . "This can be caused by a misconfiguration (e.g. a wrong secret or repository URL) "
            . "or by someone probing the webhook. Details are in the log files in {$this->logDir}.\n\n"
            . "Further lockdowns within the next {$minutes} minutes are only logged, not mailed.";

        $notified = [];
        foreach ($this->projects as $project) {
            if ($project['mail'] === '' || isset($notified[$project['mail']])) {
                continue;
            }
            $notified[$project['mail']] = true;
            $this->sendMail($project, 'Error: Too many failed webhook requests', $message);
        }
    }

    // response, mail, log

    private function respond(int $status, string $message, array $headers = [], bool $finishEarly = false): void {
        $body = $message . "\n";

        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            foreach ($headers as $header) {
                header($header);
            }
            if ($finishEarly) {
                header('Connection: close');
                header('Content-Length: ' . strlen($body));
            }
        }

        echo $body;

        if (!$finishEarly) {
            return;
        }

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            flush();
        }

        if (function_exists('set_time_limit')) {
            set_time_limit(900);
        }
    }

    /**
     * Answers an invalid request and counts it as a failed attempt for the client IP.
     */
    private function reject(int $status, string $publicMessage, string $logMessage, array $context = []): void {
        $this->log('WARN', $logMessage, array_filter($context, static fn($value): bool => $value !== null));
        $this->registerFailure();
        $this->respond($status, $publicMessage);
    }

    private function sendMail(array $project, string $subject, string $body): void {
        if ($project['mail'] === '') {
            return;
        }

        $subject = str_replace('{{subject}}', $subject, $project['mailSubject']);
        $subject = trim((string) preg_replace('/[\r\n]+/', ' ', $subject));
        if (function_exists('mb_encode_mimeheader')) {
            $subject = mb_encode_mimeheader($subject, 'UTF-8', 'Q');
        }

        $headers = "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";

        try {
            self::guard('mail() failed', static fn() => mail($project['mail'], $subject, $body, $headers));
        } catch (RuntimeException $e) {
            $this->log('ERROR', 'Cannot send mail', ['to' => $project['mail'], 'reason' => $e->getMessage()]);
        }
    }

    /**
     * One line per entry; untrusted data only goes into the JSON context.
     */
    private function log(string $level, string $message, array $context = []): void {
        $line = sprintf('[%s] %-5s %s %s', date('Y-m-d H:i:s'), $level, $this->clientIp, $message);
        if ($context !== []) {
            $line .= ' ' . (json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}');
        }

        try {
            self::ensureDir($this->logDir);
            $file = $this->logDir . '/gitwebhook-' . date('Y-m') . '.log';
            self::guard("Cannot write {$file}", static fn() => file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX));
        } catch (Throwable $e) {
            // Fall back to the PHP error log, including the reason why the log file failed
            error_log('[Gitwebhook] ' . $e->getMessage());
            error_log('[Gitwebhook] ' . $line);
        }
    }

    /**
     * Hides credentials in HTTPS URLs (https://user:token@host/...).
     */
    private function mask(string $text): string {
        return (string) preg_replace('~(https?://)[^/@\s]+@~i', '$1***@', $text);
    }

    private static function commandLine(array $command): string {
        return implode(' ', array_map(
            static fn(string $arg): string => preg_match('~^[A-Za-z0-9_./:=+@,-]+$~', $arg) ? $arg : escapeshellarg($arg),
            $command
        ));
    }

    private static function ensureDir(string $dir): void {
        if (!is_dir($dir)) {
            try {
                self::guard("Cannot create directory {$dir}", static fn() => mkdir($dir, 0750, true));
            } catch (RuntimeException $e) {
                // Another request may have created it in the meantime
                if (!is_dir($dir)) {
                    throw $e;
                }
            }
        }

        // Apache: keep logs and lock files out of reach of the web. If this fails, it is an error:
        // the directory must not silently stay readable from the outside.
        $htaccess = $dir . '/.htaccess';
        if (!is_file($htaccess)) {
            self::guard("Cannot write {$htaccess}", static fn() => file_put_contents($htaccess, self::HTACCESS_DENY));
        }
    }

    /**
     * Runs a call that may fail (file system, mail, processes) without letting PHP print the
     * warning into the HTTP response. A warning or a false return value becomes a
     * RuntimeException that carries the original PHP message, so the reason is never lost.
     *
     * @return mixed the return value of $operation
     */
    private static function guard(string $action, callable $operation) {
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        });

        try {
            $result = $operation();
        } finally {
            restore_error_handler();
        }

        if ($result === false || $warning !== null) {
            throw new RuntimeException($action . ': ' . ($warning ?? 'the call returned false'));
        }

        return $result;
    }

    // ------------------------------------------------------------------ config

    private function normalizeProject(string $name, $entry): array {
        if (!is_array($entry)) {
            throw new InvalidArgumentException('entry must be a JSON object');
        }

        $get = static function (string $field, bool $trim = true) use ($entry): string {
            $value = $entry[$field] ?? '';
            if (is_bool($value)) {
                return $value ? '1' : '';
            }

            if (!is_scalar($value)) {
                return '';
            }

            return $trim ? trim((string) $value) : (string) $value;
        };

        $mail = $get('mail');

        $project = [
            'name'        => $name,
            'repository'  => $get('git_repository'),
            'branch'      => $get('git_branch'),
            'secret'      => $get('git_secret', false),
            'deployDir'   => rtrim($get('deployDir'), '/'),
            'gitDir'      => rtrim($get('git_dir'), '/'),
            'clean'       => $get('git_clean') === '1',
            'sshKey'      => $get('ssh_key'),
            'linuxUser'   => $get('linux_user'),
            'mail'        => strtolower($mail) === 'false' ? '' : $mail,
            'mailSubject' => $get('mailSubject') !== '' ? $get('mailSubject') : self::DEFAULT_MAIL_SUBJECT,
            'debug'       => $get('debug') === '1',
        ];

        if ($project['repository'] === '') {
            throw new InvalidArgumentException('git_repository is missing');
        }

        if (!preg_match('~^(?!-)(?!.*\.\.)(?!.*//)[A-Za-z0-9._/-]+(?<![./])$~', $project['branch'])) {
            throw new InvalidArgumentException('git_branch is missing or not a valid branch name');
        }

        if ($project['secret'] === '') {
            throw new InvalidArgumentException('git_secret is missing (without a secret anyone could trigger deployments)');
        }

        if (!self::isAbsolutePath($project['deployDir'])) {
            throw new InvalidArgumentException('deployDir must be an absolute path');
        }

        foreach (['gitDir' => 'git_dir', 'sshKey' => 'ssh_key'] as $key => $field) {
            if ($project[$key] !== '' && !self::isAbsolutePath($project[$key])) {
                throw new InvalidArgumentException("{$field} must be an absolute path");
            }
        }

        if ($project['linuxUser'] !== '' && !preg_match('/^[a-z_][a-z0-9_.-]*\$?$/i', $project['linuxUser'])) {
            throw new InvalidArgumentException('linux_user is not a valid user name');
        }

        if (preg_match('/[\r\n]/', $project['mail'] . $project['mailSubject'])) {
            throw new InvalidArgumentException('mail and mailSubject must not contain line breaks');
        }

        $project['slug'] = self::repoSlug($project['repository']);
        $project['useSudo'] = $project['linuxUser'] !== '' && $project['linuxUser'] !== $this->currentUser;

        return $project;
    }

    private static function isAbsolutePath(string $path): bool {
        return $path !== '' && $path[0] === '/';
    }

    private static function detectCurrentUser(): string {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $info = posix_getpwuid(posix_geteuid());
            if (is_array($info) && isset($info['name'])) {
                return (string) $info['name'];
            }
        }

        return '';
    }
}
