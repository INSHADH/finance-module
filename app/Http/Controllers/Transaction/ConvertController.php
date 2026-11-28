<?php

/**
 * ConvertController.php
 * Copyright (c) 2019 james@firefly-iii.org
 *
 * This file is part of Firefly III (https://github.com/firefly-iii).
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */
declare(strict_types=1);

namespace FinSphere\Http\Controllers\Transaction;

use Exception;
use FinSphere\Enums\AccountTypeEnum;
use FinSphere\Enums\TransactionTypeEnum;
use FinSphere\Events\Model\TransactionGroup\TransactionGroupEventFlags;
use FinSphere\Events\Model\TransactionGroup\TransactionGroupEventObjects;
use FinSphere\Events\Model\TransactionGroup\UpdatedSingleTransactionGroup;
use FinSphere\Events\Model\Webhook\WebhookMessagesRequestSending;
use FinSphere\Exceptions\FinSphereException;
use FinSphere\Http\Controllers\Controller;
use FinSphere\Models\Account;
use FinSphere\Models\Transaction;
use FinSphere\Models\TransactionCurrency;
use FinSphere\Models\TransactionGroup;
use FinSphere\Models\TransactionJournal;
use FinSphere\Models\TransactionType;
use FinSphere\Repositories\Account\AccountRepositoryInterface;
use FinSphere\Services\Internal\Update\JournalUpdateService;
use FinSphere\Support\Facades\Amount;
use FinSphere\Support\Facades\Steam;
use FinSphere\Support\Http\Controllers\ModelInformation;
use FinSphere\Transformers\TransactionGroupTransformer;
use FinSphere\Validation\AccountValidator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * Class ConvertController.
 *
 * TODO when converting a split transfer, all sources and destinations must be the same.
 */
final class ConvertController extends Controller
{
    use ModelInformation;

    private AccountRepositoryInterface $accountRepository;

    /**
     * ConvertController constructor.
     */
    public function __construct()
    {
        parent::__construct();

        // some useful repositories:
        $this->middleware(function ($request, $next) {
            $this->accountRepository = app(AccountRepositoryInterface::class);
            app('view')->share('title', (string) trans('finsphere.transactions'));
            app('view')->share('mainTitleIcon', 'bi-shuffle');

            return $next($request);
        });
    }

    /**
     * Show overview of a to be converted transaction.
     *
     * @return Factory|RedirectResponse|View
     *
     * @throws Exception
     */
    public function index(TransactionType $destinationType, TransactionGroup $group): Factory|\Illuminate\Contracts\View\View|Redirector|RedirectResponse
    {
        if (!$this->isEditableGroup($group)) {
            return $this->redirectGroupToAccount($group);
        }

        /** @var TransactionGroupTransformer $transformer */
        $transformer          = app(TransactionGroupTransformer::class);

        /** @var TransactionJournal $first */
        $first                = $group->transactionJournals()->first();
        $sourceType           = $first->transactionType;

        $groupTitle           = $group->title ?? $first->description;
        $groupArray           = $transformer->transformObject($group);
        $subTitle             = (string) trans('finsphere.convert_to_'.$destinationType->type, ['description' => $groupTitle]);
        $subTitleIcon         = 'bi-shuffle';

        // get a list of asset accounts and liabilities and stuff, in various combinations:
        $validDepositSources  = $this->getValidDepositSources();
        $validWithdrawalDests = $this->getValidWithdrawalDests();
        $liabilities          = $this->getLiabilities();
        $assets               = $this->getAssetAccounts();

        // old input variables:
        $preFilled            = ['source_name' => old('source_name')];

        if ($sourceType->type === $destinationType->type) { // cannot convert to its own type.
            Log::debug('This is already a transaction of the expected type..');
            session()->flash('info', (string) trans('finsphere.convert_is_already_type_'.$destinationType->type));

            return redirect(route('transactions.show', [$group->id]));
        }

        return view('transactions.convert', [
            'sourceType'           => $sourceType,
            'destinationType'      => $destinationType,
            'group'                => $group,
            'groupTitle'           => $groupTitle,
            'groupArray'           => $groupArray,
            'assets'               => $assets,
            'validDepositSources'  => $validDepositSources,
            'liabilities'          => $liabilities,
            'validWithdrawalDests' => $validWithdrawalDests,
            'preFilled'            => $preFilled,
            'subTitle'             => $subTitle,
            'subTitleIcon'         => $subTitleIcon,
        ]);
    }

    /**
     * Do the conversion.
     *
     * @return RedirectResponse
     */
    public function postIndex(Request $request, TransactionType $destinationType, TransactionGroup $group)
    {
        if (!$this->isEditableGroup($group)) {
            return $this->redirectGroupToAccount($group);
        }

        /** @var TransactionJournal $journal */
        foreach ($group->transactionJournals as $journal) {
            // catch FF exception.
            try {
                $this->convertJournal($journal, $destinationType, $request->only(['source_id', 'source_name', 'destination_id', 'destination_name']));
            } catch (FinSphereException $e) {
                session()->flash('error', $e->getMessage());

                return redirect()->route('transactions.convert.index', [strtolower($destinationType->type), $group->id])->withInput();
            }
        }

        // correct transfers:
        $group->refresh();

        session()->flash('success', (string) trans('finsphere.converted_to_'.$destinationType->type));
        $flags   = new TransactionGroupEventFlags();
        $objects = TransactionGroupEventObjects::collectFromTransactionGroup($group);
        event(new UpdatedSingleTransactionGroup($flags, $objects));
        event(new WebhookMessagesRequestSending());

        return redirect(route('transactions.show', [$group->id]));
    }

    /**
     * @throws FinSphereException
     */
    private function convertJournal(TransactionJournal $journal, TransactionType $transactionType, array $data): TransactionJournal
    {
        /** @var AccountValidator $validator */
        $validator         = app(AccountValidator::class);
        $validator->setUser(auth()->user());
        $validator->setTransactionType($transactionType->type);

        $sourceId          = $data['source_id'][$journal->id] ?? null;
        $sourceName        = $data['source_name'][$journal->id] ?? null;
        $destinationId     = $data['destination_id'][$journal->id] ?? null;
        $destinationName   = $data['destination_name'][$journal->id] ?? null;

        // double check it's not an empty string.
        $sourceId          = '' === $sourceId || null === $sourceId ? null : (int) $sourceId;
        $sourceName        = '' === $sourceName ? null : (string) $sourceName;
        $destinationId     = '' === $destinationId || null === $destinationId ? null : (int) $destinationId;
        $destinationName   = '' === $destinationName ? null : (string) $destinationName;
        $validSource       = $validator->validateSource(['id' => $sourceId, 'name' => $sourceName]);
        $validDestination  = $validator->validateDestination(['id' => $destinationId, 'name' => $destinationName]);

        if (false === $validSource) {
            throw new FinSphereException(sprintf(trans('finsphere.convert_invalid_source'), $journal->id));
        }
        if (false === $validDestination) {
            throw new FinSphereException(sprintf(trans('finsphere.convert_invalid_destination'), $journal->id));
        }

        // TODO typeOverrule: the account validator may have another opinion on the transaction type.

        $update            = [
            'source_id'        => $sourceId,
            'source_name'      => $sourceName,
            'destination_id'   => $destinationId,
            'destination_name' => $destinationName,
            'type'             => $transactionType->type,
        ];

        /** @var null|Transaction $sourceTransaction */
        $sourceTransaction = $journal->transactions()->where('amount', '<', 0)->first();
        $amount            = $sourceTransaction->amount ?? '0';

        // also set the currency to the currency of the source account, in case you're converting a deposit into a transfer.
        if (TransactionTypeEnum::TRANSFER->value === $transactionType->type && TransactionTypeEnum::DEPOSIT->value === $journal->transactionType->type) {
            $source         = $this->accountRepository->find((int) $sourceId);
            $sourceCurrency = $this->accountRepository->getAccountCurrency($source);
            $dest           = $this->accountRepository->find((int) $destinationId);
            $destCurrency   = $this->accountRepository->getAccountCurrency($dest);
            if (
                $sourceCurrency instanceof TransactionCurrency
                && $destCurrency instanceof TransactionCurrency
                && $sourceCurrency->code !== $destCurrency->code
            ) {
                $update['currency_id']         = $sourceCurrency->id;
                $update['foreign_currency_id'] = $destCurrency->id;
                $update['foreign_amount']      = Steam::positive($amount); // not the best solution but at this point the amount is hard to get.
            }
        }

        // same thing for converting a withdrawal into a transfer, but with the currency of the destination account.
        if (TransactionTypeEnum::TRANSFER->value === $transactionType->type && TransactionTypeEnum::WITHDRAWAL->value === $journal->transactionType->type) {
            $source         = $this->accountRepository->find((int) $sourceId);
            $sourceCurrency = $this->accountRepository->getAccountCurrency($source);
            $dest           = $this->accountRepository->find((int) $destinationId);
            $destCurrency   = $this->accountRepository->getAccountCurrency($dest);
            if (
                $sourceCurrency instanceof TransactionCurrency
                && $destCurrency instanceof TransactionCurrency
                && $sourceCurrency->code !== $destCurrency->code
            ) {
                $update['currency_id']         = $sourceCurrency->id;
                $update['foreign_currency_id'] = $destCurrency->id;
                $update['foreign_amount']      = Steam::positive($amount); // not the best solution but at this point the amount is hard to get.
            }
        }

        /** @var JournalUpdateService $service */
        $service           = app(JournalUpdateService::class);
        $service->setTransactionJournal($journal);
        $service->setData($update);
        $service->update();
        $journal->refresh();

        return $journal;
    }

    /**
     * @throws Exception
     */
    private function getAssetAccounts(): array
    {
        // make repositories
        $accountList = $this->accountRepository->getActiveAccountsByType([AccountTypeEnum::ASSET->value]);
        $grouped     = [];

        // group accounts:
        /** @var Account $account */
        foreach ($accountList as $account) {
            $date                        = today()->endOfDay();
            Log::debug(sprintf('getAssetAccounts: Call finalAccountBalance with date/time "%s"', $date->toIso8601String()));
            // 2025-10-08 replace finalAccountBalance with accountsBalancesOptimized.
            // $balance                     = Steam::finalAccountBalance($account, $date)['balance'];
            $balance                     = Steam::accountsBalancesOptimized(new Collection()->push($account), $date)[$account->id]['balance'] ?? '0';

            $currency                    = $this->accountRepository->getAccountCurrency($account) ?? $this->primaryCurrency;
            $role                        = (string) $this->accountRepository->getMetaValue($account, 'account_role');
            if ('' === $role) {
                $role = 'no_account_type';
            }

            $key                         = (string) trans(sprintf('finsphere.opt_group_%s', $role));
            $grouped[$key][$account->id] = sprintf('%s (%s)', $account->name, Amount::formatAnything($currency, $balance, false));
        }

        return $grouped;
    }

    /**
     * @throws Exception
     */
    private function getLiabilities(): array
    {
        // make repositories
        $accountList = $this->accountRepository->getActiveAccountsByType([
            AccountTypeEnum::LOAN->value,
            AccountTypeEnum::DEBT->value,
            AccountTypeEnum::MORTGAGE->value,
        ]);
        $grouped     = [];

        // group accounts:
        /** @var Account $account */
        foreach ($accountList as $account) {
            $date                        = today()->endOfDay();
            Log::debug(sprintf('getLiabilities: Call finalAccountBalance with date/time "%s"', $date->toIso8601String()));
            // 2025-10-08 replace finalAccountBalance with accountsBalancesOptimized.
            // $balance                     = Steam::finalAccountBalance($account, $date)['balance'];
            $balance                     = Steam::accountsBalancesOptimized(new Collection()->push($account), $date)[$account->id]['balance'] ?? '0';
            $currency                    = $this->accountRepository->getAccountCurrency($account) ?? $this->primaryCurrency;
            $role                        = sprintf('l_%s', $account->accountType->type);
            $key                         = (string) trans(sprintf('finsphere.opt_group_%s', $role));
            $grouped[$key][$account->id] = sprintf('%s (%s)', $account->name, Amount::formatAnything($currency, $balance, false));
        }

        return $grouped;
    }

    private function getValidDepositSources(): array
    {
        // make repositories
        $liabilityTypes = [AccountTypeEnum::MORTGAGE->value, AccountTypeEnum::DEBT->value, AccountTypeEnum::CREDITCARD->value, AccountTypeEnum::LOAN->value];
        $accountList    = $this->accountRepository->getActiveAccountsByType([
            AccountTypeEnum::REVENUE->value,
            AccountTypeEnum::CASH->value,
            AccountTypeEnum::LOAN->value,
            AccountTypeEnum::DEBT->value,
            AccountTypeEnum::MORTGAGE->value,
        ]);
        $grouped        = [];

        // group accounts:
        /** @var Account $account */
        foreach ($accountList as $account) {
            $role                        = (string) $this->accountRepository->getMetaValue($account, 'account_role');
            $name                        = $account->name;
            if ('' === $role) {
                $role = 'no_account_type';
            }

            // maybe it's a liability thing:
            if (in_array($account->accountType->type, $liabilityTypes, true)) {
                $role = 'l_'.$account->accountType->type;
            }
            if (AccountTypeEnum::CASH->value === $account->accountType->type) {
                $role = 'cash_account';
                $name = sprintf('(%s)', trans('finsphere.cash'));
            }
            if (AccountTypeEnum::REVENUE->value === $account->accountType->type) {
                $role = 'revenue_account';
            }

            $key                         = (string) trans('finsphere.opt_group_'.$role);
            $grouped[$key][$account->id] = $name;
        }

        return $grouped;
    }

    private function getValidWithdrawalDests(): array
    {
        // make repositories
        $liabilityTypes = [AccountTypeEnum::MORTGAGE->value, AccountTypeEnum::DEBT->value, AccountTypeEnum::CREDITCARD->value, AccountTypeEnum::LOAN->value];
        $accountList    = $this->accountRepository->getActiveAccountsByType([
            AccountTypeEnum::EXPENSE->value,
            AccountTypeEnum::CASH->value,
            AccountTypeEnum::LOAN->value,
            AccountTypeEnum::DEBT->value,
            AccountTypeEnum::MORTGAGE->value,
        ]);
        $grouped        = [];

        // group accounts:
        /** @var Account $account */
        foreach ($accountList as $account) {
            $role                        = (string) $this->accountRepository->getMetaValue($account, 'account_role');
            $name                        = $account->name;
            if ('' === $role) {
                $role = 'no_account_type';
            }

            // maybe it's a liability thing:
            if (in_array($account->accountType->type, $liabilityTypes, true)) {
                $role = 'l_'.$account->accountType->type;
            }
            if (AccountTypeEnum::CASH->value === $account->accountType->type) {
                $role = 'cash_account';
                $name = sprintf('(%s)', trans('finsphere.cash'));
            }
            if (AccountTypeEnum::EXPENSE->value === $account->accountType->type) {
                $role = 'expense_account';
            }

            $key                         = (string) trans('finsphere.opt_group_'.$role);
            $grouped[$key][$account->id] = $name;
        }

        return $grouped;
    }
}
