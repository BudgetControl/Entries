<?php
// Run with: php test/Integration/SyncExpenseCheck.php
require __DIR__ . '/../../vendor/autoload.php';
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Carbon;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Budgetcontrol\Entry\Controller\ExpensesController;
use Budgetcontrol\Entry\Controller\IncomingController;
use Budgetcontrol\Entry\Controller\SyncExpenseController;
$_ENV['APP_KEY'] = 'base64:' . base64_encode(str_repeat('a', 32));
$_ENV['SYNC_API_SECRET'] = 'unit-test-secret';
$db = new DB();
if (getenv('SYNC_TEST_DB_DRIVER') === 'pgsql') {
    $database = getenv('SYNC_TEST_DB_DATABASE');
    if (!$database) throw new RuntimeException('SYNC_TEST_DB_DATABASE is required');
    $db->addConnection([
        'driver' => 'pgsql',
        'host' => getenv('SYNC_TEST_DB_HOST') ?: '127.0.0.1',
        'port' => getenv('SYNC_TEST_DB_PORT') ?: '5432',
        'database' => $database,
        'username' => getenv('SYNC_TEST_DB_USERNAME'),
        'password' => getenv('SYNC_TEST_DB_PASSWORD'),
        'charset' => 'utf8',
        'schema' => 'public',
        'prefix' => '',
    ]);
} else {
    $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
}
$db->setAsGlobal(); $db->bootEloquent();
Facade::setFacadeApplication(['date' => new Carbon(), 'validator' => new Factory(new Translator(new ArrayLoader(), 'en'))]);
$schema = $db->schema();
$schema->create('wallets', function ($t) { $t->increments('id'); $t->integer('workspace_id'); $t->softDeletes(); });
$schema->create('entries', function ($t) { $t->increments('id'); $t->string('uuid'); $t->string('type'); $t->string('date_time'); $t->decimal('amount', 12, 2); $t->text('note')->nullable(); $t->boolean('has_keywords')->nullable(); $t->integer('category_id'); $t->integer('account_id'); $t->integer('currency_id'); $t->integer('payment_type'); $t->integer('workspace_id'); $t->boolean('planned'); $t->boolean('confirmed'); $t->boolean('transfer')->nullable(); $t->integer('transfer_id')->nullable(); $t->integer('payee_id')->nullable(); $t->timestamps(); $t->softDeletes(); });
$schema->create('sync_imported_expenses', function ($t) { $t->integer('workspace_id'); $t->string('source_hash'); $t->string('entry_uuid'); $t->string('created_at'); $t->text('bank_note_signature')->nullable(); $t->boolean('category_corrected')->default(false); $t->primary(['workspace_id', 'source_hash']); });
$schema->create('categories', function ($t) { $t->increments('id'); $t->string('type'); $t->softDeletes(); });
$schema->create('sub_categories', function ($t) { $t->increments('id'); $t->integer('category_id'); $t->softDeletes(); });
$schema->create('labels', function ($t) { $t->increments('id'); $t->string('uuid'); $t->integer('workspace_id'); $t->string('name'); $t->string('color'); $t->softDeletes(); $t->timestamps(); });
$schema->create('entry_labels', function ($t) { $t->integer('entry_id'); $t->integer('labels_id'); });
DB::table('wallets')->insert(['id'=>1, 'workspace_id'=>7]);
$data=['source_hash'=>str_repeat('a',64),'amount'=>'-12.50','date_time'=>'2026-01-01 12:00:00','note'=>'Transaction','account_id'=>1,'category_id'=>1,'currency_id'=>2,'payment_type'=>1];
$controller = new SyncExpenseController(); $factory = new ServerRequestFactory();
$req = $factory->createServerRequest('POST','/7/sync-expense')->withParsedBody($data)->withHeader('X-Sync-Secret','unit-test-secret');
$first = $controller->create($req, new Response(), ['wsid'=>7]);
$second = $controller->create($req, new Response(), ['wsid'=>7]);
$bad = $controller->create($req->withHeader('X-Sync-Secret','wrong'), new Response(), ['wsid'=>7]);
$other = $controller->create($req, new Response(), ['wsid'=>8]);
if ($first->getStatusCode() !== 201 || $second->getStatusCode() !== 200 || json_decode((string)$second->getBody(),true)['status'] !== 'duplicate' || $bad->getStatusCode() !== 403 || $other->getStatusCode() !== 422 || DB::table('entries')->count() !== 1 || (int) DB::table('entries')->value('planned') !== 0 || !DB::table('entries')->value('confirmed') || DB::table('sync_imported_expenses')->count() !== 1) throw new Exception('Sync expense checks failed');

function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

DB::table('wallets')->insert(['id' => 2, 'workspace_id' => 8]);
DB::table('categories')->insert([['id' => 1, 'type' => 'expenses'], ['id' => 2, 'type' => 'incoming']]);
DB::table('sub_categories')->insert([
    ['id' => 1, 'category_id' => 1], ['id' => 2, 'category_id' => 1], ['id' => 3, 'category_id' => 1],
    ['id' => 4, 'category_id' => 2], ['id' => 5, 'category_id' => 2],
]);
$import = function(string $reference, string $note, array $overrides = [], int $workspace = 7) use ($controller, $req, $data) {
    $sourceHash = hash('sha256', $reference);
    $payload = $overrides + ['note' => $note, 'source_hash' => $sourceHash] + $data;
    $response = $controller->create($req->withParsedBody($payload), new Response(), ['wsid' => $workspace]);
    verify(in_array($response->getStatusCode(), [200, 201], true), 'Expected successful bank import');
    $uuid = DB::table('sync_imported_expenses')->where('workspace_id', $workspace)->where('source_hash', $sourceHash)->value('entry_uuid');
    return DB::table('entries')->where('uuid', $uuid)->first();
};
$edit = function(object $entry, array $overrides) use ($req) {
    $controller = $entry->type === 'incoming' ? new IncomingController() : new ExpensesController();
    $payload = $overrides + ['date_time' => $entry->date_time, 'amount' => $entry->amount];
    $response = $controller->update($req->withMethod('PUT')->withParsedBody($payload), new Response(), [
        'wsid' => $entry->workspace_id,
        'uuid' => $entry->uuid,
    ]);
    verify($response->getStatusCode() === 200, 'Expected successful entry update');
};
$marker = fn(object $entry) => DB::table('sync_imported_expenses')->where('entry_uuid', $entry->uuid)->first();

$original = $import('merchant', 'PAGAMENTO POS Officina Rossi del 04/10/2026 TRN 345981');
$edit($original, ['note' => 'Nota personale', 'category_id' => '1']);
verify(!$marker($original)->category_corrected, 'A note edit must not teach the imported category');
verify(!DB::table('entry_labels')->where('entry_id', $original->id)->exists(), 'Editing removes the sync label');
$edit($original, ['category_id' => 2]);
verify($marker($original)->category_corrected && !str_contains($marker($original)->bank_note_signature, 'rossi'), 'Category correction stores only a note signature');
verify((int) $import('same-merchant', 'OFFICINA ROSSI, 22-11-2026 POS 786321')->category_id === 2, 'Dates and references do not change the match');
$fuzzy = $import('similar-merchant', 'Google Pay Officina Rossi Milano');
verify((int) $fuzzy->category_id === 2 && !$marker($fuzzy)->category_corrected, 'Close bank notes reuse corrections without teaching new examples');
verify((int) $import('different-merchant', 'Officina Verdi')->category_id === 1, 'One shared word does not match distinct notes');
verify((int) $import('manual-note', 'Nota personale')->category_id === 1, 'Learning uses the original bank note');
verify((int) $import('merchant', 'Altered duplicate description')->category_id === 2, 'Duplicate import preserves the user category');
verify((int) $import('updated-duplicate-note', 'Altered duplicate description')->category_id === 1, 'Duplicate import preserves the original signature');
verify((int) $import('merchant', 'Officina Rossi', ['account_id' => 2], 8)->category_id === 1, 'Category learning is scoped to the workspace');

$income = $import('income', 'Officina Rossi', ['amount' => '12.50', 'category_id' => 4]);
verify((int) $income->category_id === 4, 'An expense correction does not apply to income');
$edit($income, ['category_id' => 5]);
verify((int) $import('same-income', 'Officina Rossi 12/11/2026', ['amount' => '12.50', 'category_id' => 4])->category_id === 5, 'An income correction applies to the next credit');

$edit($original, ['category_id' => 3]);
verify((int) $import('latest-correction', 'Officina Rossi')->category_id === 3, 'The next correction on the same entry supersedes the earlier one');
$edit($fuzzy, ['category_id' => 2]);
verify(!$marker($fuzzy)->category_corrected, 'Saving an unchanged automatic category does not create an example');
$edit($fuzzy, ['category_id' => 1]);
$otherExample = $import('conflicting-example', 'Officina Rossi 999');
$edit($otherExample, ['category_id' => 2]);
verify((int) $import('ambiguous', 'Officina Rossi 101')->category_id === 1, 'Conflicting exact corrections leave the suggested category');
verify((int) $import('fallback-correction', 'Officina Rossi Milano Centro', ['category_id' => 2])->category_id === 1, 'A category correction to the original fallback is a valid example');
DB::table('entries')->where('id', $otherExample->id)->update(['deleted_at' => '2026-01-02']);
verify((int) $import('deleted-example', 'Officina Rossi 102')->category_id === 3, 'Deleted entries are excluded from learning');
DB::table('sub_categories')->where('id', 3)->update(['deleted_at' => '2026-01-02']);
verify((int) $import('deleted-category', 'Officina Rossi 103')->category_id === 1, 'Deleted categories are excluded from learning');

$generic = $import('generic', 'PAGAMENTO POS BANCOMAT XXXX 012345');
$edit($generic, ['category_id' => 2]);
verify((int) $import('other-generic', 'Pagamento POS BANCOMAT XXXX 632451')->category_id === 1, 'Generic bank notes do not teach categories');
$bankCode = $import('bank-code', 'Some Generic Bank Code', ['bank_note' => null]);
$edit($bankCode, ['category_id' => 2]);
verify((int) $import('another-bank-code', 'Some Generic Bank Code', ['bank_note' => null])->category_id === 1, 'Provider descriptions without a bank note are not examples');

$legacy = $import('legacy', 'Caffè Centrale');
DB::table('sync_imported_expenses')->where('entry_uuid', $legacy->uuid)->update(['bank_note_signature' => null]);
$edit($legacy, ['note' => 'Regalo', 'category_id' => 2]);
verify((int) $import('after-legacy', 'CAFFE CENTRALE 05-08-2026')->category_id === 2, 'The first edit of a legacy entry recovers the original bank note and matches different accent formatting');
$legacyEdited = $import('legacy-edited', 'Panificio Stella');
$edit($legacyEdited, ['note' => 'Pane']);
DB::table('sync_imported_expenses')->where('entry_uuid', $legacyEdited->uuid)->update(['bank_note_signature' => null]);
$edit($legacyEdited, ['category_id' => 2]);
$import('legacy-edited', 'Panificio Stella');
verify((int) $import('after-legacy-replay', 'Panificio Stella 05-08-2026')->category_id === 2, 'Replayed bank data completes the memory for a previously edited legacy entry');

// A database error while saving the expense must roll back its idempotency marker.
$importedCount = DB::table('sync_imported_expenses')->count();
$broken = $data; $broken['source_hash'] = str_repeat('b',64); $broken['note'] = str_repeat('x', 100);
$schema->drop('entries');
try { $controller->create($req->withParsedBody($broken), new Response(), ['wsid'=>7]); throw new Exception('Expected a database error'); } catch (\Illuminate\Database\QueryException $e) {}
if (DB::table('sync_imported_expenses')->count() !== $importedCount) throw new Exception('Failed expense left an idempotency marker');
echo "Expense import, duplicate retry, authorization, category learning, workspace and rollback checks passed\n";
