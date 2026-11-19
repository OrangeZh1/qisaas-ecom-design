<?php
namespace app\ecom_design\service\provider;

interface ProviderAdapterInterface
{
    public function submit(array $context): array;
    public function query(string $externalTaskId, array $context = []): array;
    public function parseCallback(array $payload, array $headers = [], array $context = []): array;
    public function verifyCallback(string $rawBody, array $headers = []): bool;
    public function cancel(string $externalTaskId): bool;
}
