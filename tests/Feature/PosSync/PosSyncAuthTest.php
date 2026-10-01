<?php

namespace Tests\Feature\PosSync;

use App\Models\PosTerminal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosSyncAuthTest extends TestCase
{
    use InteractsWithPosSync, RefreshDatabase;

    protected function setUp(): void
    {
        $this->requireMysqlTestDatabase();
        parent::setUp();
        $this->setUpTerminal();
    }

    public function test_valid_token_is_accepted_and_last_seen_is_recorded(): void
    {
        $this->sync('head')->assertOk()->assertJsonStructure(['revision']);

        $this->assertNotNull($this->terminal->fresh()->last_seen_at);
    }

    public function test_missing_token_is_rejected(): void
    {
        $this->getJson('/api/pos/sync/head')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
        $this->getJson('/api/pos/sync/changes?since=0')->assertUnauthorized();
        $this->getJson('/api/pos/sync/snapshot')->assertUnauthorized();
    }

    public function test_bad_token_is_rejected(): void
    {
        $this->sync('head', token: Str::random(64))->assertUnauthorized();
        $this->sync('head', token: substr($this->token, 0, 63))->assertUnauthorized();
        $this->sync('changes', ['since' => 0], token: Str::random(64))->assertUnauthorized();
    }

    public function test_inactive_terminal_is_rejected(): void
    {
        [, $token] = $this->makeTerminal('REG02', active: false);

        $this->sync('head', token: $token)->assertUnauthorized();
        $this->sync('changes', ['since' => 0], token: $token)->assertUnauthorized();
    }

    public function test_revoked_terminal_is_rejected(): void
    {
        $this->sync('head')->assertOk();

        $this->artisan('pos:terminal-revoke', ['code' => 'REG01'])->assertSuccessful();

        $this->sync('head')->assertUnauthorized();
        $this->assertNull($this->terminal->fresh()->token_hash);
        $this->assertFalse($this->terminal->fresh()->active);
    }

    public function test_issue_command_prints_token_once_and_stores_only_its_hash(): void
    {
        Artisan::call('pos:terminal-issue', ['code' => 'REG09', 'name' => 'Back Office']);
        preg_match('/^([A-Za-z0-9]{64})$/m', Artisan::output(), $m);
        $token = $m[1] ?? null;

        $this->assertNotNull($token, 'token was not printed');
        $terminal = PosTerminal::where('terminal_code', 'REG09')->firstOrFail();
        $this->assertSame(hash('sha256', $token), $terminal->token_hash);
        $this->assertDatabaseMissing('pos_terminals', ['token_hash' => $token]);
        $this->assertArrayNotHasKey('token_hash', $terminal->toArray());

        $this->sync('head', token: $token)->assertOk();

        // Re-issuing without --rotate is refused; rotating invalidates the old token.
        $this->artisan('pos:terminal-issue', ['code' => 'REG09'])->assertFailed();
        $this->artisan('pos:terminal-issue', ['code' => 'REG09', '--rotate' => true])->assertSuccessful();
        $this->sync('head', token: $token)->assertUnauthorized();
    }

    public function test_requests_are_rate_limited_per_terminal(): void
    {
        config(['pos-sync.rate_limit_per_minute' => 3]);
        [, $other] = $this->makeTerminal('REG02');

        foreach (range(1, 3) as $i) {
            $this->sync('head')->assertOk();
        }

        $this->sync('head')->assertStatus(429);
        $this->sync('head', token: $other)->assertOk();
    }

    public function test_last_seen_is_not_rewritten_on_every_request(): void
    {
        $this->sync('head')->assertOk();
        $first = DB::table('pos_terminals')->where('id', $this->terminal->id)->value('last_seen_at');

        $this->travel(10)->seconds();
        $this->sync('head')->assertOk();

        $this->assertSame($first, DB::table('pos_terminals')->where('id', $this->terminal->id)->value('last_seen_at'));
    }
}
