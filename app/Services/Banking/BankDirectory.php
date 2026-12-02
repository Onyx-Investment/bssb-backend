<?php

namespace App\Services\Banking;

/** The banks officers and students can choose: Paystack's list when it is set up, otherwise config/banks.php. */
class BankDirectory
{
    public function __construct(private Paystack $paystack) {}

    /** @return array<string, string> code => name */
    public function all(): array
    {
        $banks = $this->paystack->banks() ?? config('banks');
        asort($banks);

        return $banks;
    }

    public function options(): array
    {
        return collect($this->all())->map(fn ($name, $code) => ['code' => (string) $code, 'name' => $name])->values()->all();
    }

    public function name(string $code): ?string
    {
        return $this->all()[$code] ?? null;
    }
}
