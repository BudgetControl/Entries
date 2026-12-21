<?php
namespace Budgetcontrol\Entry\Controller;

use Budgetcontrol\Entry\Entity\Filter;
use Budgetcontrol\Entry\Entity\Order;
use Budgetcontrol\Library\Entity\Entry as EntityEntry;
use Budgetcontrol\Library\Model\Entry;
use Budgetcontrol\Library\Model\EntryInterface;
use Budgetcontrol\Library\Model\Label;
use Budgetcontrol\Library\Model\Workspace;
use Illuminate\Support\Facades\Date as Carbon;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Illuminate\Database\Capsule\Manager as DB;

class Controller {

    /**
     * A manually edited bank entry keeps its import marker, but loses its sync label.
     */
    protected function withoutSyncLabelForEditedImport($entry, array $labels): array
    {
        if (!DB::table('sync_imported_expenses')->where('workspace_id', $entry->workspace_id)->where('entry_uuid', $entry->uuid)->exists()) {
            return $labels;
        }
        $syncIds = array_map('intval', Label::where('workspace_id', $entry->workspace_id)->whereRaw('LOWER(name) = ?', ['sync'])->pluck('id')->all());
        return array_values(array_filter($labels, static function ($label) use ($syncIds) {
            $name = $label['name'] ?? '';
            return !(is_string($name) && strtolower($name) === 'sync')
                && !in_array((int) ($label['id'] ?? $name), $syncIds, true);
        }));
    }

    protected function updateCategorizedEntry(Entry $model, array $data, array $args, ?callable $prepare = null): Response
    {
        $this->workspaceId = $args['wsid'];

        return DB::connection()->transaction(function () use ($model, $data, $args, $prepare) {
            $group = $this->lockEntryGroup($args['uuid'], $this->workspaceId, $model);
            $entry = $group->firstWhere('uuid', $args['uuid']);
            if ($entry === null) {
                return response([], 404);
            }
            $this->lockWallets([...$group->pluck('account_id')->all(), $data['account_id'] ?? null]);

            // Converting a transfer to an ordinary entry removes its other half atomically.
            if ($entry->transfer_relation) {
                $other = $group->firstWhere('uuid', $entry->transfer_relation);
                if (!$other) return response([], 409);
                $other->delete();
                $data['transfer_relation'] = null;
                $data['transfer_id'] = null;
                $data['transfer'] = false;
            }
            $data['type'] = $model->type;
            $data['workspace_id'] = $this->workspaceId;
            if ($prepare !== null) $data = $prepare($data);

            $data['planned'] = $this->isPlanned($data['date_time']);
            $labels = $this->withoutSyncLabelForEditedImport($entry, $data['labels'] ?? []);
            $entry->update($data);

            $entry->labels()->detach();
            foreach ($labels as $labelData) {
                $label = $this->createOrGetLabel($labelData['name'], $labelData['color']);
                $entry->labels()->attach($label);
            }

            return response($entry->toArray());
        });
    }

    private readonly EntryInterface $oldEntry;
    protected int $workspaceId;

    public function monitor(Request $request, Response $response)
    {
        return response([
            'success' => true,
            'message' => 'Entries service is up and running'
        ]);
    }


    public function show(Request $request, Response $response, $argv): Response
    {
        $wsId = $argv['wsid'];
        $entryId = $argv['uuid'];
        $entries = Entry::WithRelations()->with(['wallet' => static fn ($query) => $query->from('aggregated_balances as wallets')])->where('workspace_id', $wsId)->where('uuid', $entryId)
        ->where('deleted_at', null)
        ->first();

        if (!$entries) {
            return response([], 404);
        }

        return response(
            $entries->toArray()
        );
    }


    public function delete(Request $request, Response $response, $argv): Response
    {
        return DB::connection()->transaction(function () use ($argv): Response {
            $group = $this->lockEntryGroup($argv['uuid'], (int) $argv['wsid']);
            $entry = $group->firstWhere('uuid', $argv['uuid']);
            if (!$entry) return response([], 404);
            if ($entry->transfer_relation && !$group->firstWhere('uuid', $entry->transfer_relation)) {
                return response([], 409);
            }
            $this->lockWallets($group->pluck('account_id')->all());
            foreach ($group as $item) $item->delete();
            return response([], 204);
        });
    }

    protected function lockWallets(array $ids): void
    {
        DB::table('wallets')->whereIn('id', array_values(array_filter($ids)))
            ->orderBy('id')->lockForUpdate()->get();
    }

    protected function lockEntryGroup(string $uuid, int $workspaceId, ?Entry $model = null): \Illuminate\Database\Eloquent\Collection
    {
        $model ??= new Entry();
        $seed = $model->newQuery()->where('workspace_id', $workspaceId)->where('uuid', $uuid)->first();
        if (!$seed) return $model->newCollection();
        $group = $model->newQuery()->whereIn('uuid', array_filter([$uuid, $seed->transfer_relation]))
            ->orderBy('uuid')->lockForUpdate()->get();
        $entry = $group->firstWhere('uuid', $uuid);
        if (!$entry || $entry->workspace_id != $workspaceId || $entry->transfer_relation !== $seed->transfer_relation) {
            return $model->newCollection();
        }
        $other = $group->firstWhere('uuid', $entry->transfer_relation);
        if ($other && $other->transfer_relation !== $entry->uuid) return $model->newCollection();
        return $group;
    }

    /**
     * Checks if a given date and time is planned.
     *
     * @param mixed $date_time The date and time to check.
     * @return bool Returns true if the date and time is planned, false otherwise.
     */
    protected function isPlanned($date_time): bool
    {
        $tz = $timezone ?? 'UTC';
        $date = Carbon::parse($date_time, $tz)->setSecond(0);
        $now = Carbon::now($tz)->setSecond(0);

        return $date->gt($now);
    }

    /**
     * Apply filters to the query.
     *
     * @param \Illuminate\Database\Eloquent\Builder &$query The query builder instance.
     * @param Filter $filters The filter instance.
     * @return \Illuminate\Database\Eloquent\Builder The modified query builder instance.
     */
    protected function filters(\Illuminate\Database\Eloquent\Builder &$query, Filter $filters): \Illuminate\Database\Eloquent\Builder
    {
        foreach($filters->getFilters() as $key => $value) {
                if(isset($value['condition'])) {
                    $query->where($key, $value['condition'], $value['value']);
                }elseif(is_array($value['value'])) {
                    $query->whereIn($key, $value['value']);
                }else {
                    $query->where($key, $value['value']);
                }
        }

        return $query;
    }

    /**
     * Orders the query results based on the given orders.
     *
     * @param \Illuminate\Database\Eloquent\Builder &$query The query builder instance.
     * @param Order $orders The orders to apply to the query.
     * @return \Illuminate\Database\Eloquent\Builder The modified query builder instance.
     */
    public function orderBy(\Illuminate\Database\Eloquent\Builder &$query, Order $orders): \Illuminate\Database\Eloquent\Builder
    {
        if($orders->getOrder()) {
            foreach($orders->getOrder() as $key => $order) {
                $query->orderBy($key, $order);
            }
        }

        return $query;
    }

    /**
     * Creates or gets a label.
     *
     * @param string|int $name The name of the label.
     * @param string|null $color The color of the label.
     * @return Label The created or retrieved label.
     */
    public function createOrGetLabel(string|int $name, ?string $color): Label
    {
        if(!isset($this->workspaceId)) {
            throw new \Exception('Workspace ID is not set');
        }
        
        // first check if label exists
        if(is_int($name)) {
            return Label::find($name);
        }

        // check if label exists
        $label = Label::where('name', $name)->where('workspace_id', $this->workspaceId)->first();
        if($label) {
            return $label;
        }

        // if label does not exist, create it
        $label = new Label();
        $label->name = $name;
        $label->uuid = \Ramsey\Uuid\Uuid::uuid4();
        $label->color = $color ?? '#000000';
        $label->workspace_id = $this->workspaceId;
        $label->save();

        return $label;

    }

    /**
     * Retrieves the category ID associated with a given entry type.
     *
     * @param string $type The type of the entry.
     * @param int $currentValue The current value associated with the entry type.
     * @return int The category ID corresponding to the entry type.
     */
    public function retriveCategoryIdOfEntryType(string $type, int $currentValue): int
    {
        switch($type) {
            case EntityEntry::debit->value:
                return 55;
            case EntityEntry::transfer->value:
                return 75;
            default:
                return $currentValue;
        }
    }

    /**
     * Retrieves the workspace ID.
     *
     * @return int The ID of the workspace.
     */
    protected function findWorkspaceId(string $uuid): int
    {
        $userId = Workspace::find($this->workspaceId)->user_id;
        $wsId = Workspace::where('uuid', $uuid)
        ->leftJoin('workspaces_users_mm', 'workspaces.id', '=', 'workspaces_users_mm.workspace_id')
        ->where('workspaces_users_mm.user_id', $userId)->first();

        if(!$wsId) {
            throw new \Exception('Workspace not found');
        }

        return $wsId->id;
    }
}
