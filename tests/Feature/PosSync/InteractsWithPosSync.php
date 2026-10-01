<?php

namespace Tests\Feature\PosSync;

use App\Models\PosTerminal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait InteractsWithPosSync
{
    protected PosTerminal $terminal;

    protected string $token;

    /**
     * The sync feature tests run against MySQL (production engine, real
     * triggers). Call before parent::setUp(). Refuses any database whose name
     * does not end in _test/_bench, so RefreshDatabase can never wipe a real
     * pricebook.
     */
    protected function requireMysqlTestDatabase(): void
    {
        $connection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? null);
        $database = getenv('DB_DATABASE') ?: ($_ENV['DB_DATABASE'] ?? '');

        if (! in_array($connection, ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('POS sync feature tests need MySQL: DB_CONNECTION=mysql DB_DATABASE=pricebook_sync_test php artisan test');
        }

        if (! preg_match('/_(test|bench)$/', (string) $database)) {
            $this->fail("Refusing to run against database [{$database}]: name must end in _test or _bench.");
        }
    }

    protected function setUpTerminal(): void
    {
        [$this->terminal, $this->token] = $this->makeTerminal('REG01');
    }

    /** @return array{PosTerminal, string} */
    protected function makeTerminal(string $code, bool $active = true): array
    {
        $token = Str::random(64);

        $terminal = PosTerminal::create([
            'name' => "Terminal {$code}",
            'terminal_code' => $code,
            'token_hash' => PosTerminal::hashToken($token),
            'active' => $active,
        ]);

        return [$terminal, $token];
    }

    protected function sync(string $path, array $query = [], array $headers = [], ?string $token = null): TestResponse
    {
        $url = '/api/pos/sync/'.$path.($query ? '?'.http_build_query($query) : '');

        return $this->withHeaders(['Authorization' => 'Bearer '.($token ?? $this->token)] + $headers)->getJson($url);
    }

    /** Revision of the initial snapshot: the lowest `since` the feed accepts. */
    protected function baseRevision(): int
    {
        return (int) DB::table('pb_sync_sequence')->where('id', 1)->value('reset_revision');
    }

    protected function currentRevision(): int
    {
        return (int) DB::table('pb_sync_sequence')->where('id', 1)->value('revision');
    }

    /** Follow cursors from `since` until complete; returns every page. */
    protected function syncRun(int $since, int $limit = 500, ?callable $betweenPages = null): array
    {
        $pages = [];
        $response = $this->sync('changes', ['since' => $since, 'limit' => $limit])->assertOk();
        $pages[] = $response->json();

        while (! $response->json('complete')) {
            if ($betweenPages) {
                $betweenPages(count($pages));
            }

            $response = $this->sync('changes', ['cursor' => $response->json('next_cursor'), 'limit' => $limit])->assertOk();
            $pages[] = $response->json();
        }

        return $pages;
    }

    protected function sku(string $itemNumber, array $attributes = []): void
    {
        DB::table('pb_skus')->insert($attributes + [
            'item_number' => $itemNumber,
            'english_description' => "ITEM {$itemNumber}",
            'price' => '1.99',
            'department_number' => '1',
        ]);
    }

    protected function upc(string $itemNumber, string $upc): void
    {
        DB::table('pb_sku_upcs')->insert(['item_number' => $itemNumber, 'upc' => $upc]);
    }

    protected function entityKeys(array $pages, string $table, string $key): array
    {
        return collect($pages)->flatMap(fn ($p) => array_column($p['entities'][$table], $key))->all();
    }
}
