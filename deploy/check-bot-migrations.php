<?php

declare(strict_types=1);

use Dvzambrano\TelegramBot\Entities\TelegramBots;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Both environments can see the same bot registry. Select only the bot serving this release.
$environment = $argv[2] ?? '';
$botName = match ($environment) {
    'staging' => '@GutoTradeTestBot',
    'production' => '@GutoTradeBot',
    default => null,
};
$liveDirectory = $argv[1] ?? '';
if ($botName === null || $liveDirectory === '' || !is_readable($liveDirectory.'/.env')) {
    fwrite(STDERR, "Usage: php deploy/check-bot-migrations.php <live-directory> staging|production\n");
    exit(2);
}

$release = dirname(__DIR__);
require $release.'/vendor/autoload.php';
$app = require $release.'/bootstrap/app.php';
$app->useEnvironmentPath($liveDirectory);
if ($app->configurationIsCached()) {
    fwrite(STDERR, "The release has cached configuration and cannot check the target database.\n");
    exit(1);
}
$app->make(Kernel::class)->bootstrap();

$bot = TelegramBots::where('module', 'GutoTradeBot')->where('name', $botName)->sole();
$bot->connectToThisTenant();

$files = glob($release.'/vendor/dvzambrano/gutotradebot/Database/Migrations/*.php');
if (!$files) {
    fwrite(STDERR, "The GutoTradeBot migration files are missing from the release.\n");
    exit(1);
}

// The existing bot databases have these four changes without migration records.
// Never rerun the old create migrations against an existing table: up() drops it.
$legacyTenantSchema = static function (Builder $schema, string $name): bool {
    return match ($name) {
        '2024_09_26_00_add_timestamps_to_accounts_table' => $schema->hasColumns('accounts', ['created_at', 'updated_at']),
        '2025_01_27_00_create_profits_table' => $schema->hasColumns('profits', ['id', 'name', 'comment', 'value']),
        '2025_05_02_00_create_rates_table' => $schema->hasColumns('rates', ['id', 'date', 'base', 'coin', 'rate']),
        '2025_06_07_00_create_batches_table' => $schema->hasColumns('batches', [
            'id', 'short_id', 'safe_tx_hash', 'network', 'nonce', 'total_usdt', 'entry_count',
            'entries', 'salary_entries', 'salary_capital_ids', 'executed_at', 'created_at', 'updated_at',
        ]) && $schema->hasIndex('batches', ['short_id'], 'unique')
            && $schema->hasIndex('batches', ['safe_tx_hash'], 'unique'),
        default => false,
    };
};

$ledger = $app['migration.repository'];
$applied = [];
$pending = [];
foreach ($files as $file) {
    $name = basename($file, '.php');
    $migration = require $file;
    if (!$migration instanceof Migration) {
        $class = Str::studly(implode('_', array_slice(explode('_', $name), 4)));
        $migration = new $class();
    }
    // The blacklist migration uses the connection passed to Artisan by the operator.
    $connection = $name === '2026_11_06_00_create_blacklist_table'
        ? 'tenant'
        : ($migration->getConnection() ?? DB::getDefaultConnection());
    $database = DB::connection($connection);
    $schema = $database->getSchemaBuilder();
    if (!isset($applied[$connection])) {
        $ledger->setSource($connection);
        $applied[$connection] = $ledger->repositoryExists() ? array_fill_keys($ledger->getRan(), true) : [];
    }
    if (!isset($applied[$connection][$name]) && !($connection === 'tenant' && $legacyTenantSchema($schema, $name))) {
        $pending[$connection][] = $name;
    }
}

if ($pending !== []) {
    fwrite(STDERR, "GutoTradeBot schema check failed for {$botName} in {$environment}.\n");
    foreach ($pending as $connection => $names) {
        fwrite(STDERR, "Pending migrations on {$connection}:\n  ".implode("\n  ", $names)."\n");
    }
    fwrite(STDERR, "Back up the database and apply the listed migrations on the indicated connection before releasing.\n");
    exit(1);
}

echo "GutoTradeBot migrations verified for {$botName} in {$environment}.\n";
