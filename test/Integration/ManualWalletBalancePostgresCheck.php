<?php declare(strict_types=1);

// Cross-service check: run against a disposable PostgreSQL database ending in _test.
// Requires BUDGETCONTROL_BALANCE_MIGRATION and WALLET_BALANCE_TEST_DSN.
use Budgetcontrol\Entry\Controller\ExpensesController;
use Budgetcontrol\Wallet\Http\Controller\WalletController;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Phinx\Db\Adapter\PostgresAdapter;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Symfony\Component\Console\Output\NullOutput;

$loader = require __DIR__ . '/../../vendor/autoload.php';
$loader->setPsr4('Budgetcontrol\\Entry\\', __DIR__ . '/../../src/');
$loader->setPsr4('Budgetcontrol\\Wallet\\', getenv('WALLETS_TEST_SOURCE') ?: __DIR__ . '/../../../Wallets/src/');
$loader->setPsr4('Budgetcontrol\\Sync\\', getenv('SYNC_TEST_SOURCE') ?: __DIR__ . '/../../../Sync/src/');
$dsn = getenv('WALLET_BALANCE_TEST_DSN') ?: '';
if (!preg_match('/dbname=([a-z0-9_]+_test)(?:;|$)/', $dsn, $match)) {
    throw new RuntimeException('Use an explicit disposable database ending in _test');
}
$database = $match[1];
$pdo = new PDO($dsn, getenv('WALLET_BALANCE_TEST_USER') ?: 'postgres', getenv('WALLET_BALANCE_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$worker = ($argv[1] ?? '') === '--worker';
$schema = $worker ? ($argv[2] ?? '') : 'wallet_check_' . bin2hex(random_bytes(6));
if (!preg_match('/^wallet_check_[a-f0-9]{12}$/', $schema)) throw new RuntimeException('Invalid test schema');
if (!$worker) $pdo->exec('CREATE SCHEMA ' . $schema);
$pdo->exec('SET search_path TO ' . $schema);
$db = new DB();
$db->addConnection(['driver' => 'pgsql', 'database' => $database, 'search_path' => $schema]);
$db->setAsGlobal();
$db->bootEloquent();
$db->getConnection()->setPdo($pdo);
$_ENV['APP_KEY'] = 'base64:' . base64_encode(str_repeat('a', 32));
Carbon::setTestNow('2026-12-21 12:00:00');
Facade::setFacadeApplication(['date' => new Carbon(), 'validator' => new Factory(new Translator(new ArrayLoader(), 'en'))]);

function check(bool $valid, string $message): void
{
    if (!$valid) throw new RuntimeException($message);
}

function request(string $method, array $data = []): \Psr\Http\Message\ServerRequestInterface
{
    return (new ServerRequestFactory())->createServerRequest($method, '/')->withParsedBody($data);
}

function expense(array $overrides = []): array
{
    return $overrides + ['amount' => -100, 'account_id' => 1, 'currency_id' => 1,
        'category_id' => 1, 'payment_type' => 1, 'confirmed' => true, 'date_time' => '2026-12-20 12:00:00'];
}

function currentBalance(int $id): float
{
    return (float) DB::table('aggregated_balances')->where('id', $id)->value('balance');
}

if ($worker) {
    $result = (new ExpensesController())->create(request('POST', expense(['amount' => -25])), new Response(), ['wsid' => 1]);
    check($result->getStatusCode() === 201, 'Concurrent expense failed');
    echo "concurrent expense committed\n";
    exit;
}

$process = null;
try {
    $pdo->exec("CREATE TYPE wallet_kind AS ENUM ('bank', 'voucher', 'credit-card-revolving')");
    $pdo->exec('CREATE TABLE wallets (id SERIAL PRIMARY KEY, uuid TEXT, workspace_id INTEGER, name TEXT, color TEXT,
        type wallet_kind, currency INTEGER, balance DECIMAL(20,2), exclude_from_stats BOOLEAN DEFAULT false,
        installement BOOLEAN DEFAULT false, installement_value FLOAT, installement_type TEXT DEFAULT \'fixed\',
        payment_account INTEGER, invoice_date DATE, closing_date DATE, sorting INTEGER DEFAULT 0,
        credit_limit DECIMAL(20,2), voucher_value DECIMAL(20,2), archived BOOLEAN DEFAULT false,
        created_at TIMESTAMP, updated_at TIMESTAMP, deleted_at TIMESTAMP)');
    $pdo->exec('CREATE TABLE entries (id SERIAL PRIMARY KEY, uuid TEXT, workspace_id INTEGER, account_id INTEGER,
        currency_id INTEGER, category_id INTEGER, payment_type INTEGER, type TEXT, amount DECIMAL(20,2),
        date_time TIMESTAMP, note TEXT, has_keywords BOOLEAN, confirmed BOOLEAN DEFAULT true, planned BOOLEAN DEFAULT false,
        transfer BOOLEAN DEFAULT false, transfer_id INTEGER, transfer_relation TEXT, payee_id INTEGER,
        created_at TIMESTAMP, updated_at TIMESTAMP, deleted_at TIMESTAMP)');
    $pdo->exec('CREATE TABLE labels (id SERIAL PRIMARY KEY, uuid TEXT, workspace_id INTEGER, name TEXT, color TEXT,
        created_at TIMESTAMP, updated_at TIMESTAMP, deleted_at TIMESTAMP)');
    $pdo->exec('CREATE TABLE entry_labels (entry_id INTEGER, labels_id INTEGER)');
    $pdo->exec('CREATE TABLE sync_imported_expenses (workspace_id INTEGER, entry_uuid TEXT, bank_note_signature TEXT, category_corrected BOOLEAN DEFAULT false)');
    $pdo->exec('CREATE TABLE sync_account_settings (id SERIAL PRIMARY KEY, connection_id INTEGER, account_uid TEXT, account_id INTEGER, workspace_id INTEGER)');
    $pdo->exec('CREATE VIEW aggregated_balances AS SELECT id, workspace_id, balance FROM wallets');
    $pdo->exec('GRANT SELECT ON aggregated_balances TO PUBLIC');
    $pdo->exec('CREATE FUNCTION legacy_wallet_balance() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN UPDATE wallets SET balance=balance+NEW.amount WHERE id=NEW.account_id; RETURN NEW; END $$');
    $pdo->exec('CREATE TRIGGER trigger_update_wallet_balance AFTER INSERT ON entries FOR EACH ROW EXECUTE FUNCTION legacy_wallet_balance()');
    require getenv('BUDGETCONTROL_BALANCE_MIGRATION');
    $migration = new CalculateManualWalletBalances('test', 20261221000000, null, new NullOutput());
    $migration->setAdapter(new PostgresAdapter(['adapter' => 'pgsql', 'connection' => $pdo, 'name' => $database, 'schema' => $schema], null, new NullOutput()));
    $migration->up();
    check((int) $pdo->query("SELECT count(*) FROM pg_trigger WHERE tgrelid='entries'::regclass AND tgname='trigger_update_wallet_balance'")->fetchColumn() === 0, 'Legacy wallet trigger is still installed');
    check((int) $pdo->query("SELECT count(*) FROM information_schema.table_privileges WHERE table_schema=current_schema() AND table_name='aggregated_balances' AND grantee='PUBLIC' AND privilege_type='SELECT'")->fetchColumn() === 1, 'Migration lost view read permissions');

    $wallets = new WalletController();
    foreach ([500, 1500] as $initial) {
        $result = $wallets->store(request('POST', ['name' => 'Test wallet', 'type' => 'bank', 'currency' => 1,
            'color' => '#000000', 'balance' => $initial, 'installement_value' => null, 'payment_account' => null,
            'closing_date' => null, 'invoice_date' => null]), new Response(), ['wsid' => 1]);
        check($result->getStatusCode() === 201, 'Wallet creation failed');
    }
    DB::table('sync_account_settings')->insert(['connection_id' => 10, 'account_uid' => 'account', 'account_id' => 2, 'workspace_id' => 1]);
    $entries = new ExpensesController();
    $result = $entries->create(request('POST', expense()), new Response(), ['wsid' => 1]);
    $entryUuid = json_decode((string) $result->getBody(), true)['uuid'];
    check(currentBalance(1) === 400.0, 'Manual expense did not affect the balance');
    $entries->update(request('PUT', expense(['amount' => -150])), new Response(), ['wsid' => 1, 'uuid' => $entryUuid]);
    check(currentBalance(1) === 350.0, 'Expense update was not reflected');
    $entries->update(request('PUT', expense(['account_id' => 2, 'amount' => -150])), new Response(), ['wsid' => 1, 'uuid' => $entryUuid]);
    check(currentBalance(1) === 500.0 && currentBalance(2) === 1500.0, 'Wallet move modified the bank snapshot');
    $entries->delete(request('DELETE'), new Response(), ['wsid' => 1, 'uuid' => $entryUuid]);
    check(currentBalance(2) === 1500.0, 'Bank snapshot changed on deletion');
    $entries->create(request('POST', expense()), new Response(), ['wsid' => 1]);

    // Hold the exact wallet lock used by a balance correction. The actual Expenses
    // controller in a separate process must wait before inserting its movement.
    DB::connection()->beginTransaction();
    DB::table('wallets')->where('id', 1)->lockForUpdate()->first();
    $process = proc_open([PHP_BINARY, __FILE__, '--worker', $schema], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Cannot start concurrent writer');
    fclose($pipes[0]);
    $waiting = false;
    for ($i = 0; $i < 200; $i++) {
        $pdo->query('SELECT pg_stat_clear_snapshot()')->fetchColumn();
        if (!proc_get_status($process)['running']) {
            throw new RuntimeException('Concurrent writer exited before acquiring a lock: ' . stream_get_contents($pipes[2]));
        }
        if ($pdo->query("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND query LIKE '%wallets%'")->fetchColumn() > 0) {
            $waiting = true;
            break;
        }
        usleep(10000);
    }
    check($waiting, 'Expense controller did not acquire the wallet lock');
    $result = $wallets->balance(request('PATCH', ['amount' => 700]), new Response(), ['wsid' => 1, 'uuid' => DB::table('wallets')->where('id', 1)->value('uuid')]);
    check($result->getStatusCode() === 200 && currentBalance(1) === 700.0, 'Correction failed');
    DB::connection()->commit();
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process);
    $process = null;
    check($exit === 0, 'Concurrent expense failed: ' . $errors);
    check(str_contains($output, 'committed') && currentBalance(1) === 675.0, 'Concurrent movement was lost');
    check(currentBalance(2) === 1500.0, 'Concurrent operation modified bank balance');
    DB::transaction(function (): void {
        $reflection = new ReflectionClass(\Budgetcontrol\Sync\Service\SyncService::class);
        $reflection->getMethod('prepareWalletBalanceMode')->invoke($reflection->newInstanceWithoutConstructor(), 1, 10, 'account', 1);
        DB::table('sync_account_settings')->where('connection_id', 10)->update(['account_id' => 1]);
    });
    check(currentBalance(1) === 675.0 && currentBalance(2) === 1500.0, 'Bank reassignment changed either balance');
    $entries->create(request('POST', expense(['amount' => -10, 'account_id' => 2])), new Response(), ['wsid' => 1]);
    $entries->create(request('POST', expense(['amount' => -10, 'account_id' => 1])), new Response(), ['wsid' => 1]);
    check(currentBalance(1) === 675.0 && currentBalance(2) === 1490.0, 'Wallet balance modes were not switched');
    $migration->down();
    check((int) $pdo->query("SELECT count(*) FROM pg_trigger WHERE tgrelid='entries'::regclass AND tgname='trigger_update_wallet_balance'")->fetchColumn() === 1, 'Rollback did not restore the previous wallet trigger');
    check((float) DB::table('wallets')->where('id', 1)->value('balance') === 675.0, 'Rollback modified the bank snapshot');
    check((float) DB::table('wallets')->where('id', 2)->value('balance') === 1490.0, 'Rollback lost the manual balance');
    echo "PostgreSQL migration, API changes, bank snapshots, concurrent correction and rollback checks passed\n";
} finally {
    if (DB::connection()->transactionLevel() > 0) DB::connection()->rollBack();
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    $pdo->exec('DROP SCHEMA ' . $schema . ' CASCADE');
}
