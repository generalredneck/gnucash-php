<?php

namespace App\Gnucash\Support;

enum AccountType: string
{
    case Root = 'ROOT';
    case Asset = 'ASSET';
    case Bank = 'BANK';
    case Cash = 'CASH';
    case Credit = 'CREDIT';
    case Equity = 'EQUITY';
    case Expense = 'EXPENSE';
    case Income = 'INCOME';
    case Liability = 'LIABILITY';
    case Mutual = 'MUTUAL';
    case Payable = 'PAYABLE';
    case Receivable = 'RECEIVABLE';
    case Stock = 'STOCK';
    case Trading = 'TRADING';

    /** Credit-natured accounts show their balance with the sign reversed (matches piecash's natural_sign). */
    public function isCreditNatured(): bool
    {
        return in_array($this, [self::Liability, self::Payable, self::Credit, self::Income, self::Equity], true);
    }

    /** Sort rank for the sidebar: assets first, then liabilities, income, expenses, equity. */
    public function rank(): int
    {
        return match ($this) {
            self::Asset, self::Bank, self::Cash, self::Receivable, self::Stock, self::Mutual => 0,
            self::Liability, self::Credit, self::Payable => 1,
            self::Income => 2,
            self::Expense => 3,
            self::Equity => 4,
            default => 5,
        };
    }

    /**
     * Column headings used by GnuCash's register, as [debit (left), credit (right)].
     *
     * @return array{0: string, 1: string}
     */
    public function columnLabels(): array
    {
        return match ($this) {
            self::Bank => ['Deposit', 'Withdrawal'],
            self::Cash => ['Receive', 'Spend'],
            self::Credit => ['Payment', 'Charge'],
            self::Liability => ['Decrease', 'Increase'],
            self::Asset => ['Increase', 'Decrease'],
            self::Expense => ['Expense', 'Rebate'],
            self::Income => ['Charge', 'Income'],
            self::Equity => ['Decrease', 'Increase'],
            self::Receivable => ['Invoice', 'Payment'],
            self::Payable => ['Payment', 'Bill'],
            self::Stock, self::Mutual => ['Buy', 'Sell'],
            default => ['Debit', 'Credit'],
        };
    }

    /** Which statement section the account belongs to: asset, liability, equity, income, expense or other. */
    public function section(): string
    {
        return match ($this) {
            self::Asset, self::Bank, self::Cash, self::Receivable, self::Stock, self::Mutual => 'asset',
            self::Liability, self::Credit, self::Payable => 'liability',
            self::Equity => 'equity',
            self::Income => 'income',
            self::Expense => 'expense',
            default => 'other',
        };
    }
}
