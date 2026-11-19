<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\common\lists\ListsSearchInterface;
use app\common\lists\ListsSortInterface;
use app\ecom_design\service\TenantDefaultDataService;
use app\tenantapi\lists\BaseAdminDataLists;

abstract class BaseEdLists extends BaseAdminDataLists implements ListsSearchInterface, ListsSortInterface
{
    use TenantScopedListsTrait;

    protected $modelClass = '';
    protected $searchEquals = ['status'];
    protected $searchLikes = ['name', 'title', 'code'];
    protected $keywordFields = ['name', 'code'];
    protected bool $seedFromSystem = false;

    public function setSearch(): array
    {
        return [
            '=' => $this->searchEquals,
            '%like%' => $this->searchLikes,
        ];
    }

    public function setSortFields(): array
    {
        return ['id' => 'id', 'sort' => 'sort', 'create_time' => 'create_time'];
    }

    public function setDefaultOrder(): array
    {
        return ['sort' => 'desc', 'id' => 'desc'];
    }

    public function lists(): array
    {
        $this->ensureTenantDefaults();
        $model = $this->modelClass;
        $query = $model::where('tenant_id', $this->currentTenantId())
            ->where('delete_time', 0)
            ->where($this->searchWhere);
        $this->applyKeyword($query);
        return $query
            ->limit($this->limitOffset, $this->limitLength)
            ->order($this->sortOrder)
            ->select()
            ->toArray();
    }

    public function count(): int
    {
        $this->ensureTenantDefaults();
        $model = $this->modelClass;
        $query = $model::where('tenant_id', $this->currentTenantId())
            ->where('delete_time', 0)
            ->where($this->searchWhere);
        $this->applyKeyword($query);
        return $query->count();
    }

    public function extend(): array
    {
        return [];
    }

    protected function ensureTenantDefaults(): void
    {
        if (!$this->seedFromSystem) {
            return;
        }
        $tenantId = $this->currentTenantId();
        if ($tenantId <= 0) {
            return;
        }
        TenantDefaultDataService::ensure($tenantId);
    }

    protected function prepareSystemSeedRow(array $row): array
    {
        return $row;
    }

    protected function applyKeyword($query): void
    {
        $keyword = trim((string)($this->params['keyword'] ?? ''));
        if ($keyword === '' || empty($this->keywordFields)) {
            return;
        }
        $fields = array_values($this->keywordFields);
        $query->where(function ($where) use ($fields, $keyword) {
            foreach ($fields as $index => $field) {
                if ($index === 0) {
                    $where->where($field, 'like', '%' . $keyword . '%');
                } else {
                    $where->whereOr($field, 'like', '%' . $keyword . '%');
                }
            }
        });
    }
}
