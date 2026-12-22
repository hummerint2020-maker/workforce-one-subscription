<?php

namespace WfoHq\Billing\Domain;

enum PaymentMethod: string
{
    case BankTransfer = 'bank_transfer';
    case InstaPay = 'instapay';
    case Wallet = 'wallet';
    case Cash = 'cash';
    case Other = 'other';
    case Credit = 'credit';

    /** @return list<self> the methods Ahmed can pick when recording a payment */
    public static function manual(): array
    {
        return [self::BankTransfer, self::InstaPay, self::Wallet, self::Cash, self::Other];
    }
}
