<?php

namespace App\Scopes;

use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class TenantScope implements Scope
{
    /**
     * Apply multi-tenant row isolation to the Eloquent query builder.
     */
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(TenantContext::class);
        $table = $model->getTable();

        if ($context->hasActiveBusiness()) {
            $builder->where($table . '.business_id', $context->getBusinessId());

            if ($context->isBranchRestricted()) {
                $branchId = $context->getBranchId();
                $fillable = $model->getFillable();

                if ($model instanceof \App\Models\InventoryTransfer) {
                    $builder->where(function ($q) use ($table, $branchId) {
                        $q->where($table . '.from_affiliate_id', $branchId)
                          ->orWhere($table . '.to_affiliate_id', $branchId);
                    });
                } elseif ($model instanceof \App\Models\PaymentTransaction) {
                    $builder->where(function ($q) use ($table, $branchId) {
                        $q->where($table . '.branch_id', $branchId)
                          ->orWhere(function ($fallback) use ($table, $branchId) {
                              $fallback->whereNull($table . '.branch_id')
                                       ->whereHas('booking', fn ($bq) => $bq->where('affiliate_id', $branchId));
                          });
                    });
                } elseif (in_array('affiliate_id', $fillable, true)) {
                    if ($model instanceof \App\Models\Voucher) {
                        $builder->where(function ($q) use ($table, $branchId) {
                            $q->whereNull($table . '.affiliate_id')
                              ->orWhere($table . '.affiliate_id', $branchId);
                        });
                    } else {
                        $builder->where($table . '.affiliate_id', $branchId);
                    }
                } elseif (in_array('branch_id', $fillable, true)) {
                    $builder->where($table . '.branch_id', $branchId);
                }
            }
            return;
        }

        // Platform Admin / Super Admin bypass when explicitly querying outside tenant scope
        $user = \Illuminate\Support\Facades\Auth::user();
        if ($user && $user->isSuperAdmin()) {
            return;
        }

        // Console / CLI commands (migrations, seeders, artisan commands) run without tenant context if not authenticated
        if (app()->runningInConsole() && !$user) {
            return;
        }

        // Backwards compatibility for legacy affiliate scoping when TenantContext is not bound
        if ($user && $user->affiliate_id) {
            $legacyBusinessId = \App\Models\Affiliate::withoutGlobalScopes()
                ->where('id', $user->affiliate_id)
                ->value('business_id');

            $appliedScope = false;

            if ($legacyBusinessId && in_array('business_id', $model->getFillable())) {
                $builder->where($table . '.business_id', $legacyBusinessId);
                $appliedScope = true;
            }

            if ($model instanceof \App\Models\InventoryTransfer) {
                $builder->where(function ($q) use ($user) {
                    $q->where('from_affiliate_id', $user->affiliate_id)
                      ->orWhere('to_affiliate_id', $user->affiliate_id);
                });
                $appliedScope = true;
            } elseif (in_array('affiliate_id', $model->getFillable())) {
                if ($model instanceof \App\Models\Voucher) {
                    $builder->where(function ($q) use ($table, $user) {
                        $q->whereNull($table . '.affiliate_id')
                          ->orWhere($table . '.affiliate_id', $user->affiliate_id);
                    });
                } else {
                    $builder->where($table . '.affiliate_id', $user->affiliate_id);
                }
                $appliedScope = true;
            }

            if ($appliedScope) {
                return;
            }
        }

        // FAIL CLOSED: If no active business context and not superadmin, return 0 rows
        $builder->whereRaw('0 = 1');
    }
}
