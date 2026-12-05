<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

/*
 * Per-agent sessions: concurrent agents on one box each hold their OWN session
 * file, keyed by an env var (DISPATCH_AGENT_SESSION here; CLAUDE_CODE_SESSION_ID
 * by default too). Before, every agent shared ~/.dispatch/agent-token.json, so
 * a second agent's request overwrote the first one's live token and one
 * agent's session:end surrendered everyone's.
 *
 * HOME is pointed at a throwaway dir and the explicit token_path is cleared so
 * the DEFAULT resolution — the one that matters on a real box — is exercised.
 */

beforeEach(function () {
    $this->home = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dispatch-peragent-'.uniqid();
    mkdir($this->home, 0700, true);

    $this->savedEnv = ['HOME' => getenv('HOME'), 'DISPATCH_AGENT_SESSION' => getenv('DISPATCH_AGENT_SESSION')];
    putenv("HOME={$this->home}");

    config([
        'dispatch.agent.remote.url' => 'https://prod.test/api/dispatch/agent',
        'dispatch.agent.remote.token_path' => null,
        // Only the test's own key var: the developer's CLAUDE_CODE_SESSION_ID
        // must not leak into the resolution.
        'dispatch.agent.remote.session_key_env' => ['DISPATCH_AGENT_SESSION'],
    ]);

    $this->asAgent = function (?string $key): void {
        $key === null ? putenv('DISPATCH_AGENT_SESSION') : putenv("DISPATCH_AGENT_SESSION={$key}");
    };

    $this->tokenFileFor = fn (string $key) => $this->home.DIRECTORY_SEPARATOR.'.dispatch'.DIRECTORY_SEPARATOR.'sessions'.DIRECTORY_SEPARATOR.$key.DIRECTORY_SEPARATOR.'agent-token.json';

    $this->seedLiveSession = function (string $key, string $token): void {
        $path = ($this->tokenFileFor)($key);
        @mkdir(dirname($path), 0700, true);
        file_put_contents($path, json_encode(['public_id' => "pub-{$key}", 'token' => $token]));
    };
});

afterEach(function () {
    foreach ($this->savedEnv as $name => $value) {
        $value === false ? putenv($name) : putenv("{$name}={$value}");
    }

    if (is_dir($this->home)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->home, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->home);
    }
});

test('a second agent requesting a session leaves the first agent\'s live token alone', function () {
    ($this->seedLiveSession)('agent-a', 'token-a');

    Http::fake(['*' => Http::response([
        'public_id' => 'pub-b',
        'device_code' => str_repeat('b', 64),
        'user_code' => 'BBBBBBBB',
        'expires_at' => now()->addMinutes(15)->toIso8601String(),
    ], 201)]);

    ($this->asAgent)('agent-b');
    Artisan::call('dispatch:session:request', ['--name' => 'agent-b', '--secret' => 'shh']);

    expect(Artisan::output())->not->toContain('supersedes');

    $a = json_decode((string) file_get_contents(($this->tokenFileFor)('agent-a')), true);
    expect($a['token'])->toBe('token-a');
    expect(is_file(($this->tokenFileFor)('agent-a').'.dropped'))->toBeFalse();

    $b = json_decode((string) file_get_contents(($this->tokenFileFor)('agent-b')), true);
    expect($b['public_id'])->toBe('pub-b');
    expect($b)->not->toHaveKey('token');
});

test('one agent ending its session leaves the other agent\'s session live', function () {
    ($this->seedLiveSession)('agent-a', 'token-a');
    ($this->seedLiveSession)('agent-b', 'token-b');

    Http::fake(['*' => Http::response(['ended' => true, 'status' => 'revoked'], 200)]);

    ($this->asAgent)('agent-b');
    Artisan::call('dispatch:session:end', ['--no-metrics' => true]);

    expect(Artisan::output())->toContain('Session ended');
    Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer token-b'));
    expect(is_dir(dirname(($this->tokenFileFor)('agent-b'))))->toBeFalse();   // its own dir is tidied

    $a = json_decode((string) file_get_contents(($this->tokenFileFor)('agent-a')), true);
    expect($a['token'])->toBe('token-a');

    // Agent A still targets the remote with its own token.
    ($this->asAgent)('agent-a');
    Artisan::call('dispatch:session:status');
    expect(Artisan::output())->toContain('Active agent session');
});

test('each agent\'s verbs carry its own bearer', function () {
    ($this->seedLiveSession)('agent-a', 'token-a');
    ($this->seedLiveSession)('agent-b', 'token-b');

    Http::fake(['*' => Http::response(['ended' => true, 'status' => 'revoked'], 200)]);

    ($this->asAgent)('agent-a');
    Artisan::call('dispatch:session:end', ['--no-metrics' => true]);

    Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer token-a'));
    Http::assertNotSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer token-b'));
});

test('no session key falls back to the box-wide file', function () {
    ($this->asAgent)(null);

    Http::fake(['*' => Http::response([
        'public_id' => 'pub-human',
        'device_code' => str_repeat('h', 64),
        'user_code' => 'HHHHHHHH',
    ], 201)]);

    Artisan::call('dispatch:session:request', ['--secret' => 'shh']);

    $boxWide = $this->home.DIRECTORY_SEPARATOR.'.dispatch'.DIRECTORY_SEPARATOR.'agent-token.json';
    expect(json_decode((string) file_get_contents($boxWide), true)['public_id'])->toBe('pub-human');
});

test('a key is sanitized to one safe path segment', function () {
    ($this->asAgent)('../../etc/x y');

    Http::fake(['*' => Http::response(['public_id' => 'pub-s', 'device_code' => 'd', 'user_code' => 'SSSSSSSS'], 201)]);
    Artisan::call('dispatch:session:request', ['--secret' => 'shh']);

    $sessions = $this->home.DIRECTORY_SEPARATOR.'.dispatch'.DIRECTORY_SEPARATOR.'sessions';
    expect(array_values(array_diff(scandir($sessions), ['.', '..'])))->toBe(['etc_x_y']);
});

test('an agent with its own key never touches a box-wide token', function () {
    $boxWide = $this->home.DIRECTORY_SEPARATOR.'.dispatch'.DIRECTORY_SEPARATOR.'agent-token.json';
    @mkdir(dirname($boxWide), 0700, true);
    file_put_contents($boxWide, json_encode(['public_id' => 'pub-old', 'token' => 'old']));

    ($this->asAgent)('agent-new');
    Artisan::call('dispatch:session:end');

    expect(Artisan::output())->toContain('nothing to end');
    expect(json_decode((string) file_get_contents($boxWide), true)['token'])->toBe('old');  // untouched
});
