<?php
namespace Budgetcontrol\Entry\Controller;

use Budgetcontrol\Library\Entity\Entry as EntryType;
use Budgetcontrol\Library\Model\Expense;
use Budgetcontrol\Library\Model\Income;
use Budgetcontrol\Library\Model\Wallet;
use Budgetcontrol\Entry\Service\BankCategoryMemory;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\ResponseInterface as Response;
use Ramsey\Uuid\Uuid;

final class SyncExpenseController extends Controller
{
    public function create(Request $request, Response $response, array $args): Response
    {
        $secret = (string) env('SYNC_API_SECRET', '');
        if ($secret === '' || !hash_equals($secret, $request->getHeaderLine('X-Sync-Secret'))) return response(['error' => 'Forbidden'], 403);
        $data = $request->getParsedBody() ?: [];
        $wsId = (int) $args['wsid'];
        if ($wsId < 1 || !preg_match('/^[a-f0-9]{64}$/', $data['source_hash'] ?? '') || !is_numeric($data['amount'] ?? null) || (float)$data['amount'] == 0 || empty($data['date_time'])) return response(['error' => 'Invalid transaction'], 422);
        foreach (['account_id', 'category_id', 'currency_id', 'payment_type'] as $field) {
            if (filter_var($data[$field] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) return response(['error' => 'Invalid expense settings'], 422);
        }
        if (!Wallet::where('id', $data['account_id'])->where('workspace_id', $wsId)->exists()) return response(['error' => 'Wallet not found'], 422);
        $bankNote = array_key_exists('bank_note', $data) ? $data['bank_note'] : ($data['note'] ?? null);
        if ($bankNote !== null && !is_string($bankNote)) return response(['error' => 'Invalid bank note'], 422);
        $signature = BankCategoryMemory::signature($wsId, $bankNote);
        $result = DB::connection()->transaction(function () use ($data, $wsId, $signature) {
            $uuid = Uuid::uuid4()->toString();
            $source = ['workspace_id' => $wsId, 'source_hash' => $data['source_hash']];
            $inserted = DB::table('sync_imported_expenses')->insertOrIgnore($source + [
                'entry_uuid' => $uuid,
                'created_at' => gmdate('Y-m-d H:i:s'),
                'bank_note_signature' => $signature,
            ]);
            if (!$inserted) {
                // Older imports can recover the original bank note when the provider replays them.
                DB::table('sync_imported_expenses')->where($source)->whereNull('bank_note_signature')
                    ->update(['bank_note_signature' => $signature]);
                return 'duplicate';
            }
            unset($data['source_hash'], $data['bank_note']);
            $data['workspace_id'] = $wsId;
            $data['uuid'] = $uuid;
            $incoming = (float) $data['amount'] > 0;
            $data['type'] = $incoming ? EntryType::incoming->value : EntryType::expenses->value;
            $data['category_id'] = BankCategoryMemory::find($wsId, $data['type'], $signature) ?? $data['category_id'];
            // Only booked bank transactions reach this endpoint.
            $data['planned'] = false;
            $data['confirmed'] = true;
            $expense = $incoming ? new Income() : new Expense();
            $expense->fill($data);
            $expense->save();
            $this->workspaceId = $wsId;
            $label = $this->createOrGetLabel('sync', '#059669');
            $expense->labels()->attach($label);
            return 'created';
        });
        return response(['status' => $result], $result === 'created' ? 201 : 200);
    }
}
