<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ModuleSetting;
use App\Models\Property;
use App\Models\PropertyPaymentAccount;

/**
 * Chooses the bank and UPI details a guest pays into for a property. Uses the
 * global Booking Settings account when the property ticks "use global", or has
 * no account number of its own.
 */
class PaymentAccountResolver
{
    public function __construct(private SettingsCrypto $crypto)
    {
    }

    /**
     * @return array{source: string, account_name: string, bank_branch: string, account_number: string,
     *     ifsc: string, upi_id: string, upi_number: ?string, upi_qr_url: ?string}
     */
    public function resolve(Property $property): array
    {
        $account = PropertyPaymentAccount::where('property_id', $property->id)->first();

        if ($account === null || $account->use_global || empty($account->account_number_enc)) {
            return $this->globalDetails();
        }

        return [
            'source' => 'property',
            'account_name' => (string) $account->account_name,
            'bank_branch' => (string) $account->bank_branch,
            'account_number' => $this->crypto->decrypt($account->account_number_enc),
            'ifsc' => (string) $account->ifsc,
            'upi_id' => (string) $account->upi_id,
            'upi_number' => $account->upi_number ?: null,
            'upi_qr_url' => $account->upi_qr_path ?: null,
        ];
    }

    /**
     * @return array{source: string, account_name: string, bank_branch: string, account_number: string,
     *     ifsc: string, upi_id: string, upi_number: ?string, upi_qr_url: ?string}
     */
    private function globalDetails(): array
    {
        $encAcct = ModuleSetting::getValue(ModuleSetting::KEY_BANK_ACCOUNT_NUMBER, '');

        return [
            'source' => 'global',
            'account_name' => ModuleSetting::getValue(ModuleSetting::KEY_BANK_ACCOUNT_NAME, ''),
            'bank_branch' => ModuleSetting::getValue(ModuleSetting::KEY_BANK_NAME, ''),
            'account_number' => $encAcct !== '' ? $this->crypto->decrypt($encAcct) : '',
            'ifsc' => ModuleSetting::getValue(ModuleSetting::KEY_BANK_IFSC, ''),
            'upi_id' => ModuleSetting::getValue(ModuleSetting::KEY_UPI_ID, ''),
            'upi_number' => null,
            'upi_qr_url' => null,
        ];
    }
}
