<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdAiInterface;
use app\ecom_design\service\AiInterfaceResourceService;

class AiInterfaceLists extends BaseEdLists
{
    protected $modelClass = EdAiInterface::class;
    protected $searchEquals = ['status', 'provider', 'is_default', 'operation_region', 'template_code'];
    protected $searchLikes = ['name', 'code', 'base_url'];
    protected bool $seedFromSystem = true;

    public function lists(): array
    {
        return array_map(fn($row) => AiInterfaceResourceService::enrich($row, $this->currentTenantId()), parent::lists());
    }

    protected function prepareSystemSeedRow(array $row): array
    {
        return AiInterfaceResourceService::sanitizeTenantSeed($row);
    }
}
