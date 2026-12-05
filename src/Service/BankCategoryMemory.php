<?php

declare(strict_types=1);

namespace Budgetcontrol\Entry\Service;

use Illuminate\Database\Capsule\Manager as DB;

final class BankCategoryMemory
{
    private const GENERIC_WORDS = [
        'accredito', 'addebito', 'atm', 'bancomat', 'bonifico', 'card', 'carta',
        'cash', 'circuito', 'contactless', 'credit', 'credito', 'data', 'date', 'debit',
        'debito', 'del', 'della', 'delle', 'euro', 'eur', 'importo', 'maestro',
        'mastercard', 'movement', 'movimento', 'numero', 'online', 'operazione', 'pagamenti', 'pagamento', 'pagobancomat',
        'pay', 'payment', 'payments', 'pos', 'prelievo', 'purchase', 'ref',
        'reference', 'riferimento', 'sepa', 'terminal', 'terminale',
        'transaction', 'transazione', 'transfer', 'trn', 'versamento', 'visa',
    ];

    public static function signature(int $workspaceId, ?string $note): string
    {
        $note = mb_strtolower($note ?? '', 'UTF-8');
        $note = strtr($note, ['à' => 'a', 'è' => 'e', 'é' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u']);
        $note = preg_replace(['/\p{M}+/u', '/\b(?:(?:apple|google)\s+pay|x{3,})\b/u'], ['', ' '], $note) ?? '';
        preg_match_all('/[\p{L}\p{N}]+/u', $note, $matches);
        $tokens = array_unique(array_diff($matches[0], self::GENERIC_WORDS));
        $tokens = array_filter($tokens, static function (string $token): bool {
            $length = mb_strlen($token, 'UTF-8');
            return $length >= 3 && preg_match('/\p{L}/u', $token)
                && ($length < 8 || !preg_match('/\p{N}/u', $token));
        });
        if ($tokens === [] || (count($tokens) === 1 && mb_strlen(reset($tokens), 'UTF-8') < 4)) {
            return '';
        }

        // Keep comparable tokens without storing readable bank notes in the import table.
        $key = hash_hmac('sha256', 'bank-category:' . $workspaceId, $_ENV['APP_KEY'], true);
        $hashes = array_map(static fn(string $token): string => hash_hmac('sha256', $token, $key), $tokens);
        sort($hashes, SORT_STRING);
        return implode(' ', $hashes);
    }

    public static function find(int $workspaceId, string $type, string $signature): ?int
    {
        if ($signature === '') {
            return null;
        }

        $corrections = DB::table('sync_imported_expenses as imported')
            ->join('entries as entry', function ($join) {
                $join->on('entry.uuid', '=', 'imported.entry_uuid')
                    ->on('entry.workspace_id', '=', 'imported.workspace_id');
            })
            ->join('sub_categories as subcategory', 'subcategory.id', '=', 'entry.category_id')
            ->join('categories as category', 'category.id', '=', 'subcategory.category_id')
            ->where('imported.workspace_id', $workspaceId)
            ->where('imported.category_corrected', true)
            ->where('entry.type', $type)
            ->where('category.type', $type)
            ->whereNull('entry.deleted_at')
            ->whereNull('subcategory.deleted_at')
            ->whereNull('category.deleted_at')
            ->where('imported.bank_note_signature', '<>', '')
            ->select('imported.bank_note_signature', 'entry.category_id')
            ->cursor();

        $tokens = explode(' ', $signature);
        $exact = [];
        $similar = [];
        foreach ($corrections as $correction) {
            $categoryId = (int) $correction->category_id;
            if ($correction->bank_note_signature === $signature) {
                $exact[$categoryId] = true;
                continue;
            }

            $previous = explode(' ', $correction->bank_note_signature);
            $shared = count(array_intersect($tokens, $previous));
            if ($shared >= 2 && 2 * $shared / (count($tokens) + count($previous)) >= 0.8) {
                $similar[$categoryId] = true;
            }
        }

        $matches = $exact ?: $similar;
        return count($matches) === 1 ? array_key_first($matches) : null;
    }
}
