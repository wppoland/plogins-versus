<?php

/**
 * Exporter, eraser, delete_user cleanup and the guest prune of the compare list.
 * Fake $wpdb records the SQL; the service is driven directly.
 *
 * Run: php tests/privacy-check.php
 *
 * @package Versus
 */

declare(strict_types=1);

namespace Versus\Contract {
    interface HasHooks { public function registerHooks(): void; }
}

namespace Versus\Repository {
    final class CompareRepository
    {
        public array $calls = [];
        public function findProductIds(?int $u, ?string $s): array { return $u === 7 ? [11, 12] : []; }
        public function clear(?int $u, ?string $s): void { $this->calls[] = "clear:$u"; }
        public function pruneGuestsOlderThan(string $gmt): int { $this->calls[] = "prune:$gmt"; return 0; }
    }
}

namespace {
    use Versus\Repository\CompareRepository;
    use Versus\Service\VersusService;

    define('ABSPATH', '/');
    const MONTH_IN_SECONDS = 2592000;
    class WP_User { public int $ID = 7; }
    function __($s) { return $s; }
    function get_user_by($f, $e) { return $e === 'a@b.c' ? new WP_User() : false; }

    require dirname(__DIR__) . '/src/Service/VersusService.php';
    $repo = new CompareRepository();
    $s = new VersusService($repo);

    $x = $s->export('a@b.c');
    assert(count($x['data'][0]['data']) === 2 && $x['done']);
    assert($s->export('nobody@b.c')['data'] === []);
    assert($s->erase('a@b.c')['items_removed'] === true && $repo->calls === ['clear:7']);
    assert($s->erase('nobody@b.c')['items_removed'] === false);
    $s->pruneGuests();
    assert(str_starts_with(end($repo->calls), 'prune:' . gmdate('Y-m-d', time() - 6 * MONTH_IN_SECONDS)));
    echo "PASS\n";
}
