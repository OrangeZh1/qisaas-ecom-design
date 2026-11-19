<?php
namespace app\ecom_design\service\provider;

class ProviderAdapterFactory
{
    public static function make(array $interface): ProviderAdapterInterface
    {
        return new GenericProviderAdapter($interface);
    }
}
