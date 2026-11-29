<?php

declare(strict_types=1);

/**
 * The web-server policy.
 *
 * The application is served by shared hosting with no `apache.conf` access, so the security
 * headers — the Content-Security-Policy and HSTS above all — ship in `server/.htaccess`, which
 * `tools/deploy.sh` writes to the web root. These tests keep that arrangement honest:
 *
 *  - the policy exists, once, with every directive the application needs;
 *  - it is defined in exactly one versioned file, because two CSP headers are enforced as two
 *    policies and a second copy silently contradicts the first;
 *  - no versioned `.htaccess` carries an address allow-list: the temporary beta gate holds real
 *    addresses and lives outside the repository, merged at deploy time;
 *  - the deploy script keeps both of those properties (notice exclusion and gate merge).
 */

/**
 * Runs tools/render-apache-policy.php from the repository root and returns [status, stdout, stderr].
 *
 * @param array<int,string> $arguments
 * @return array{0:int,1:string,2:string}
 */
function qk_apache_run_renderer(array $arguments): array
{
    $command = array_merge(
        [PHP_BINARY, qk_test_repository_root() . '/tools/render-apache-policy.php'],
        $arguments
    );

    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open($command, $descriptors, $pipes, qk_test_repository_root());
    if (!is_resource($process)) {
        qk_fail('The policy renderer could not be started.');
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $stdout, $stderr];
}

/**
 * Writes a throw-away origin secret and returns its path.
 */
function qk_apache_secret_file(): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'qk-secret-');
    if ($path === '' || file_put_contents($path, str_repeat('k', 64)) === false) {
        qk_fail('A temporary origin secret could not be written.');
    }

    return $path;
}

/**
 * Reports whether git can answer tracking questions in this repository. The renderer's guard is
 * fail-closed without git, so the untracked-path test below is only meaningful when git runs.
 */
function qk_apache_git_available(): bool
{
    if (!function_exists('exec')) {
        return false;
    }

    $output = [];
    $exitCode = 0;
    exec('git -C ' . escapeshellarg(qk_test_repository_root()) . ' rev-parse --is-inside-work-tree 2>&1', $output, $exitCode);

    return $exitCode === 0 && trim(implode("\n", $output)) === 'true';
}

return [
    'apache policy: the web-root .htaccess carries one complete Content-Security-Policy' => function (): void {
        $root = qk_test_repository_root();
        $htaccess = (string) file_get_contents($root . '/server/.htaccess');

        $guard = '<IfModule mod_headers.c>';
        $policyStart = strpos($htaccess, 'Header always set Content-Security-Policy');

        assertTrue($policyStart !== false, 'server/.htaccess must set the Content-Security-Policy');
        assertTrue(
            strpos($htaccess, $guard) !== false && strpos($htaccess, $guard) < $policyStart,
            'The Content-Security-Policy must sit inside the mod_headers guard, or the site 500s where the module is absent'
        );
        assertSame(
            1,
            substr_count($htaccess, 'Content-Security-Policy'),
            'The policy must be stated once; a second header would be enforced as a second policy'
        );

        foreach ([
            "default-src 'self'",
            "script-src 'self'",
            "style-src 'self'",
            "img-src 'self' data:",
            "font-src 'self'",
            "connect-src 'self'",
            "media-src 'none'",
            "object-src 'none'",
            "frame-src 'none'",
            "child-src 'none'",
            "worker-src 'none'",
            "manifest-src 'self'",
            "frame-ancestors 'none'",
            "base-uri 'self'",
            "form-action 'self'",
        ] as $directive) {
            assertContains($directive, $htaccess, 'The CSP must keep the directive ' . $directive);
        }

        // No 'unsafe-inline': the inline <style> blocks of the static documents are
        // allowed by their sha256 hash instead, and every script is an external module.
        assertNotContains("'unsafe-inline'", $htaccess, 'The CSP must not allow inline styles or scripts');
        assertContains('sha256-', $htaccess, 'The CSP must allow the inline style blocks by hash');

        // `always` also stamps error responses, which is what makes the 403 holding notice carry
        // the policy and lets the header be verified from any address.
        assertContains(
            'Header always set Content-Security-Policy',
            $htaccess,
            'The CSP must use "always" so error responses carry it too'
        );
    },

    'apache policy: HSTS is enabled once and not left commented out' => function (): void {
        $root = qk_test_repository_root();
        $htaccess = (string) file_get_contents($root . '/server/.htaccess');

        assertContains(
            'Header always set Strict-Transport-Security "max-age=',
            $htaccess,
            'HSTS must be sent, because the vhost is not editable on shared hosting'
        );
        assertNotContains(
            '# Header always set Strict-Transport-Security',
            $htaccess,
            'HSTS must not be left commented out'
        );
        assertSame(
            1,
            substr_count($htaccess, 'Strict-Transport-Security'),
            'HSTS must be stated once'
        );
    },
    'apache policy: the policy is defined in exactly one versioned file' => function (): void {
        $root = qk_test_repository_root();

        // The places a duplicate could realistically appear: the Apache policies themselves, the
        // guides that quote snippets, and the page someone might add a <meta> tag to. The operator
        // documents moved to requirements/, which is not versioned, so it is scanned when present.
        $documentation = qk_test_files($root . '/docs', ['md', 'txt']);
        if (is_dir($root . '/requirements')) {
            $documentation = array_merge($documentation, qk_test_files($root . '/requirements', ['md', 'txt']));
        }

        $candidates = array_merge(
            glob($root . '/*.md') ?: [],
            glob($root . '/*.txt') ?: [],
            [$root . '/frontend/index.html'],
            $documentation,
            qk_test_files($root . '/server', ['htaccess', 'php', 'conf']),
            qk_test_files($root . '/static-pages', ['html', 'md']),
            qk_test_files($root . '/tools', ['sh', 'php']),
            qk_test_files($root . '/frontend/public', ['html', 'htaccess'])
        );

        $defining = [];
        foreach ($candidates as $file) {
            if (!is_file($file)) {
                continue;
            }
            $contents = (string) file_get_contents($file);
            if (str_contains($contents, 'default-src')) {
                $defining[] = str_replace('\\', '/', substr($file, strlen($root) + 1));
            }
        }

        // The browser policy is defined once, in server/.htaccess. The PHP copy exists so that
        // JSON responses carry the same policy (tests/security_headers.test.php compares the
        // directive lists), and the renderer only validates it. Anywhere else — a vhost snippet,
        // a <meta> tag, a second .htaccess — would be enforced as a second policy.
        $allowed = ['server/.htaccess', 'server/includes/security_headers.php', 'tools/render-apache-policy.php'];
        sort($defining);
        sort($allowed);

        assertSame(
            $allowed,
            $defining,
            'The CSP may appear only in the web-root policy, the PHP copy that serves the JSON responses, and the renderer that validates it'
        );
    },

    'apache policy: no versioned .htaccess carries an address allow-list' => function (): void {
        $root = qk_test_repository_root();

        $policies = array_merge(
            qk_test_files($root . '/server', ['htaccess']),
            qk_test_files($root . '/frontend/public', ['htaccess'])
        );

        assertTrue($policies !== [], 'The versioned Apache policies must exist');

        foreach ($policies as $file) {
            $relative = str_replace('\\', '/', substr($file, strlen($root) + 1));
            $contents = (string) file_get_contents($file);

            assertSame(
                0,
                preg_match('/\b\d{1,3}(?:\.\d{1,3}){3}\b/', $contents),
                'A versioned .htaccess must not contain an IPv4 address (' . $relative . '); the beta gate belongs in ~/quickrisk-config/beta-gate.htaccess'
            );
            assertNotContains(
                'Require ip',
                $contents,
                'A versioned .htaccess must not allow-list addresses (' . $relative . ')'
            );
        }
    },

    'apache policy: the deploy script preserves the notice and merges the beta gate' => function (): void {
        $root = qk_test_repository_root();
        $deploy = (string) file_get_contents($root . '/tools/deploy.sh');

        // The notice is published by hand, so the --delete sweep must not remove its folder.
        assertContains(
            "--exclude 'UnderConstruction/'",
            $deploy,
            'The deploy script must exclude the notice folder from the --delete sweep'
        );

        // The gate is not versioned, so the deploy has to merge it after overwriting the file.
        // It is merged by the same renderer as the policy, which refuses a fragment that
        // restates a security header (an appended header would win over the policy).
        assertContains(
            'beta-gate.htaccess',
            $deploy,
            'The deploy script must merge the beta gate found in the configuration directory'
        );
        assertContains(
            'QK_BETA_GATE',
            $deploy,
            'The gate path must be overridable for a host that keeps it elsewhere'
        );
        assertContains(
            '--append "$BETA_GATE"',
            $deploy,
            'The gate must be merged by the policy renderer, after the versioned policy'
        );
        assertContains(
            '--web-root "$WEB_DIR"',
            $deploy,
            'The renderer must hash the documents that are being deployed'
        );

        // A deploy that lost the headers must fail loudly rather than publish an open, headerless site.
        assertContains(
            'Header always set Content-Security-Policy',
            $deploy,
            'The deploy script must verify that the deployed .htaccess still carries the CSP'
        );
        assertContains(
            "connect-src 'self'",
            $deploy,
            'The deploy script must verify that the deployed policy still allows the API calls'
        );
    },

    'apache policy: the origin gate is fail-closed in the repository' => function (): void {
        $root = qk_test_repository_root();
        $htaccess = (string) file_get_contents($root . '/server/.htaccess');

        $begin = '# >>> QK-ORIGIN-GATE-BEGIN';
        $end = '# <<< QK-ORIGIN-GATE-END';

        assertSame(1, substr_count($htaccess, $begin), 'Exactly one gate block may exist');
        assertSame(1, substr_count($htaccess, $end), 'The gate block must be closed once');
        assertTrue(strpos($htaccess, $begin) < strpos($htaccess, $end), 'The gate markers must be in order');

        $block = substr($htaccess, (int) strpos($htaccess, $begin), (int) strpos($htaccess, $end) - (int) strpos($htaccess, $begin));
        assertContains('RewriteRule ^ - [F,L]', $block, 'The committed gate must deny everything');
        assertContains('Fail-closed stub', $block, 'The committed gate must be labelled as a fail-closed stub');

        // This repository is public: a committed header condition would be a known bypass.
        assertNotContains(
            'RewriteCond %{HTTP:X-Origin-Secret}',
            $htaccess,
            'No versioned file may contain the origin-secret condition or a placeholder value'
        );
        // The style directive carries base64 sha256 hashes, which are public values; every
        // other long token would be a credential and must never be committed.
        $withoutHashes = (string) preg_replace('/sha256-[A-Za-z0-9+\/=]+/', '', $htaccess);
        assertSame(
            0,
            preg_match('/[A-Za-z0-9]{32,}/', $withoutHashes),
            'No value that could be mistaken for a deployed secret may be committed'
        );
    },

    'apache policy: the gate exempts internal error-document subrequests' => function (): void {
        $root = qk_test_repository_root();
        $htaccess = (string) file_get_contents($root . '/server/.htaccess');
        $renderer = (string) file_get_contents($root . '/tools/render-apache-policy.php');

        $begin = (int) strpos($htaccess, '# >>> QK-ORIGIN-GATE-BEGIN');
        $end = (int) strpos($htaccess, '# <<< QK-ORIGIN-GATE-END');
        $block = substr($htaccess, $begin, $end - $begin);

        // Without this, Apache answers every refused request with
        // "Additionally, a 403 Forbidden error was encountered while trying to use an
        // ErrorDocument to handle the request" instead of the branded 403 page.
        assertContains(
            'RewriteCond %{ENV:REDIRECT_STATUS} ^$',
            $block,
            'The committed gate must exempt internal error-document subrequests'
        );
        assertTrue(
            strpos($block, 'RewriteCond %{ENV:REDIRECT_STATUS} ^$') < strpos($block, 'RewriteRule ^ - [F,L]'),
            'The REDIRECT_STATUS exemption must precede the deny rule'
        );

        // The rendered policy must carry the same exemption; the renderer builds the
        // block from scratch, so a missing line there would silently reintroduce the
        // bare Apache error page.
        assertContains(
            'RewriteCond %{ENV:REDIRECT_STATUS} ^$',
            $renderer,
            'The renderer must emit the REDIRECT_STATUS exemption'
        );
        assertContains(
            'REDIRECT_STATUS exemption must come before the X-Origin-Secret condition',
            $renderer,
            'The renderer must refuse a policy whose exemption sits after the secret check'
        );
    },

    'apache policy: the /.well-known exemption precedes the gate and is read-only' => function (): void {
        $root = qk_test_repository_root();
        $htaccess = (string) file_get_contents($root . '/server/.htaccess');

        $wellKnownAt = strpos($htaccess, 'RewriteRule ^\\.well-known/');
        $gateAt = strpos($htaccess, '# >>> QK-ORIGIN-GATE-BEGIN');

        assertTrue($wellKnownAt !== false, 'The policy must exempt /.well-known or certificate renewal fails');
        assertTrue($gateAt !== false, 'The gate block must exist');
        assertTrue($wellKnownAt < $gateAt, 'The exemption must come before the gate, or it can never run');

        assertContains(
            'RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$',
            $htaccess,
            'The /.well-known exemption must be limited to GET and HEAD'
        );
        assertContains(
            '[A-Za-z0-9_-][A-Za-z0-9._-]{0,127}$ - [L]',
            $htaccess,
            'The exemption must match one safe path segment and must not allow "." or ".."'
        );
        assertNotContains(
            'RewriteRule ^\\.well-known/ - [L]',
            $htaccess,
            'The exemption must not be widened to the whole /.well-known prefix without a name pattern'
        );
    },

    'apache policy: branded error documents are declared and shipped' => function (): void {
        $root = qk_test_repository_root();
        $htaccess = (string) file_get_contents($root . '/server/.htaccess');

        foreach ([403, 404, 500, 503] as $code) {
            $target = '/errors/' . $code . '.html';
            assertContains('ErrorDocument ' . $code . ' ' . $target, $htaccess, 'The ' . $code . ' error document must be declared');
            assertTrue(
                is_file($root . '/frontend/public' . $target),
                'The declared error page must ship with the build: ' . $target
            );
        }
    },

    'apache policy: the provenance-only evidence atlas is the one public JSON exception' => function (): void {
        $root = qk_test_repository_root();
        $htaccess = (string) file_get_contents($root . '/server/.htaccess');

        assertContains(
            '<FilesMatch "^(?!evidence-atlas\.json$).*\.(json|md|map|ts|tsx|jsx|lock|log|bak|sql|yml|yaml|ini|env|dist)$">',
            $htaccess,
            'The JSON denial must exclude only the generated public evidence atlas'
        );
        assertTrue(
            is_file($root . '/frontend/public/evidence-atlas.json'),
            'The public evidence-atlas.json copy must ship with the frontend'
        );
        assertContains(
            'evidence-atlas.json',
            (string) file_get_contents($root . '/frontend/public/methodology.html'),
            'The public methodology page must link to the atlas it ships'
        );
        assertContains(
            "\$path !== '/evidence-atlas.json'",
            (string) file_get_contents($root . '/tools/local-router.php'),
            'The development router must mirror the one public JSON exception'
        );
    },

    'apache policy: one renderer, used by both publishing paths, and no raw policy copy' => function (): void {
        $root = qk_test_repository_root();
        $renderer = (string) file_get_contents($root . '/tools/render-apache-policy.php');
        $deploy = (string) file_get_contents($root . '/tools/deploy.sh');
        $upload = (string) file_get_contents($root . '/tools/prepare-upload.php');

        assertContains('QK_ORIGIN_SECRET', $renderer, 'The renderer must read the secret from the environment');
        assertContains('QK-ORIGIN-GATE-BEGIN', $renderer, 'The renderer must replace the marked block');
        assertContains('[A-Za-z0-9_-]{32,128}', $renderer, 'The renderer must validate the secret characters');
        assertContains('--check', $renderer, 'The renderer must support a validation-only mode');

        assertContains('tools/render-apache-policy.php', $deploy, 'The deploy script must use the renderer');
        assertNotContains(
            'rsync -a "$REPOSITORY_ROOT/server/.htaccess"',
            $deploy,
            'The deploy script must never copy the fail-closed policy verbatim'
        );
        assertContains("--exclude '.well-known/'", $deploy, 'The deploy sweep must preserve the ACME directory');
        assertContains('Fail-closed stub', $deploy, 'The deploy must fail when the stub survives');

        assertContains('tools/render-apache-policy.php', $upload, 'The manual upload path must use the same renderer');
        assertContains('.well-known', $upload, 'The upload checklist must protect the ACME directory');
    },

    'apache policy: the requirements directory and the origin secret stay out of git' => function (): void {
        $root = qk_test_repository_root();
        $ignore = (string) file_get_contents($root . '/.gitignore');

        assertContains('requirements', $ignore, 'The requirements directory must be gitignored');
        assertContains('cloudflare-origin-secret', $ignore, 'The origin secret file name must be gitignored');

        assertFalse(
            is_dir($root . '/frontend/public/.well-known'),
            'No .well-known directory may be committed under frontend/public: the build would ship or clobber it'
        );
    },

    'apache policy: the renderer refuses to write the origin secret into a tracked path' => function (): void {
        $root = qk_test_repository_root();
        $policyPath = $root . '/server/.htaccess';
        $before = (string) file_get_contents($policyPath);
        $secret = qk_apache_secret_file();

        try {
            // The obvious accident: render the deployed policy over the versioned template.
            [$status, , $stderr] = qk_apache_run_renderer([
                '--out=server/.htaccess',
                '--secret-file=' . $secret,
            ]);
        } finally {
            @unlink($secret);
        }

        assertSame(1, $status, 'Rendering over the versioned policy must abort');
        assertContains('path git tracks', $stderr, 'The refusal must name the tracked-path guard');
        assertSame(
            $before,
            (string) file_get_contents($policyPath),
            'The versioned policy must be left byte-identical, with no rendered secret in it'
        );
    },

    'apache policy: the renderer still writes an untracked tree inside the repository' => function (): void {
        if (!qk_apache_git_available()) {
            return; // Without git the guard is fail-closed, so there is nothing to prove here.
        }

        $root = qk_test_repository_root();
        $target = $root . '/.tmp/qk-render-guard-test/.htaccess';
        $secret = qk_apache_secret_file();

        try {
            [$status, , $stderr] = qk_apache_run_renderer([
                '--out=' . $target,
                '--secret-file=' . $secret,
            ]);

            assertSame(0, $status, 'An untracked build tree must stay writable: ' . $stderr);
            assertTrue(is_file($target), 'The rendered policy must be written to the untracked path');
            assertContains(
                str_repeat('k', 64),
                (string) file_get_contents($target),
                'The rendered policy must carry the injected secret'
            );
        } finally {
            @unlink($target);
            @rmdir(dirname($target));
            @unlink($secret);
        }
    },
];
