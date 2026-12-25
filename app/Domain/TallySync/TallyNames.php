<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Models\AccountGroup;
use App\Models\Ledger;
use App\Models\TallyConnection;
use App\Models\TallyLink;

/**
 * Tally's vouchers name their ledgers and items; this finds what each name is here. Holds the names of one connection
 * in memory while a batch is saved.
 */
final class TallyNames
{
    /** @var array<string, array<string, object{id: int, name: string, type: ?string, record_id: ?int}>> kind => name key => link */
    private array $links = [];

    /** @var array<int, object{id: int, name: string, group_id: int, system_key: ?string, party_type: ?string, group_key: ?string, nature: string, state_id: ?int}|null> */
    private array $ledgers = [];

    /** @var list<int>|null Fixed Assets and every group under it */
    private ?array $assetGroups = null;

    public function __construct(private readonly TallyConnection $connection) {}

    /** @return object{id: int, name: string, type: ?string, record_id: ?int}|null */
    public function find(string $kind, ?string $name): ?object
    {
        if ($name === null || $name === '') {
            return null;
        }
        $this->load($kind);

        return $this->links[$kind][TallyXml::key($name)] ?? null;
    }

    public function recordId(string $kind, ?string $name): ?int
    {
        $id = $this->find($kind, $name)?->record_id;

        return $id === null ? null : (int) $id;
    }

    /** Remembers what a name was just linked to. */
    public function put(TallyLink $link): void
    {
        if ($link->name === null) {
            return;
        }
        $this->load($link->kind);
        $this->links[$link->kind][TallyXml::key($link->name)] = (object) ['id' => $link->id, 'name' => $link->name, 'type' => $link->type, 'record_id' => $link->record_id];
        if ($link->kind === TallyLink::LEDGER && $link->record_id !== null) {
            unset($this->ledgers[$link->record_id]);
        }
    }

    /** Our ledger behind a Tally ledger name. @return object{id: int, name: string, group_id: int, system_key: ?string, party_type: ?string, group_key: ?string, nature: string, state_id: ?int}|null */
    public function ledger(?string $name): ?object
    {
        $id = $this->recordId(TallyLink::LEDGER, $name);

        return $id === null ? null : $this->ledgerById($id);
    }

    /** @return object{id: int, name: string, group_id: int, system_key: ?string, party_type: ?string, group_key: ?string, nature: string, state_id: ?int}|null */
    public function ledgerById(int $id): ?object
    {
        if (! array_key_exists($id, $this->ledgers)) {
            $row = Ledger::withTrashed()->join('account_groups', 'account_groups.id', '=', 'ledgers.group_id')->where('ledgers.id', $id)
                ->toBase()->first(['ledgers.id', 'ledgers.name', 'ledgers.group_id', 'ledgers.system_key', 'ledgers.party_type', 'ledgers.state_id', 'account_groups.system_key as group_key', 'account_groups.nature']);
            $this->ledgers[$id] = $row;
        }

        return $this->ledgers[$id];
    }

    /** Whether a ledger is in Fixed Assets or a group under it. */
    public function isFixedAsset(int $ledgerId): bool
    {
        $this->assetGroups ??= AccountGroup::query()->where('system_key', 'fixed_assets')->first()?->descendantIds() ?? [];

        return in_array((int) $this->ledgerById($ledgerId)?->group_id, $this->assetGroups, true);
    }

    /** Sales, purchase, receipt, payment, contra, journal, credit_note or debit_note; null for kinds Aristo does not keep. */
    public function voucherKind(string $typeName): ?string
    {
        return $this->kindIn(TallyGroups::VOUCHER_KINDS, $typeName);
    }

    /**
     * What a voucher type, or the nearest type it is made under, stands for in the given list.
     *
     * @param  array<string, string>  $kinds  base type name => kind
     */
    public function kindIn(array $kinds, string $typeName): ?string
    {
        $seen = [];
        for ($name = $typeName; ! isset($seen[TallyXml::key($name)]); $name = $parent) {
            foreach ($kinds as $base => $kind) {
                if (TallyXml::key($base) === TallyXml::key($name)) {
                    return $kind;
                }
            }
            $seen[TallyXml::key($name)] = true;
            $parent = $this->find(TallyLink::VOUCHER_TYPE, $name)?->type;
            if ($parent === null) {
                return null;
            }
        }

        return null;
    }

    /** system_keys of the built-in groups above a Tally group, nearest first. @return list<string> */
    public function groupKeys(?string $group): array
    {
        $keys = [];
        $seen = [];
        while ($group !== null && ! isset($seen[TallyXml::key($group)])) {
            $seen[TallyXml::key($group)] = true;
            $key = TallyGroups::systemKey($group);
            if ($key !== null) {
                $keys[] = $key;
            }
            $group = $this->find(TallyLink::GROUP, $group)->type ?? TallyGroups::extraParent($group);
        }

        return $keys;
    }

    private function load(string $kind): void
    {
        if (isset($this->links[$kind])) {
            return;
        }
        $this->links[$kind] = [];
        $rows = TallyLink::query()->where('connection_id', $this->connection->id)->where('kind', $kind)->whereNotNull('name')
            ->toBase()->get(['id', 'name', 'type', 'record_id']);
        foreach ($rows as $row) {
            $this->links[$kind][TallyXml::key($row->name)] = $row;
        }
    }
}
