<?php

namespace App\Services\Billing;

use App\Models\PlatformSetting;

/** Looks up payment gateways registered in config('saas.gateways'). */
class Gateways
{
    public function get(string $id): ?PaymentGateway
    {
        $class = config("saas.gateways.$id");

        return $class ? app($class) : null;
    }

    /** The gateway chosen in Super admin → Settings. */
    public function active(): ?PaymentGateway
    {
        return $this->get((string) PlatformSetting::get('gateway', 'razorpay'));
    }

    /** Online payment is switched on and the chosen gateway has its keys. */
    public function onlineEnabled(): bool
    {
        return (bool) PlatformSetting::get('online_payments') && ($this->active()?->isConfigured() ?? false);
    }

    /** @return list<array{id:string,label:string,configured:bool}> */
    public function list(): array
    {
        return collect(array_keys(config('saas.gateways', [])))
            ->map(fn ($id) => $this->get($id))->filter()
            ->map(fn (PaymentGateway $g) => ['id' => $g->id(), 'label' => $g->label(), 'configured' => $g->isConfigured()])
            ->values()->all();
    }
}
