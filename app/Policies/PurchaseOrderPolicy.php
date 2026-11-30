<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class PurchaseOrderPolicy extends BaseModelPolicy
{
    /**
     * Staff may edit only drafts; once approved only an admin (who passes
     * before()) may change a purchase order.
     */
    public function update(User $user, Model $model): bool
    {
        return $model->status === 'draft' && $this->allows($user, 'update');
    }

    public function approve(User $user): bool
    {
        return $this->allows($user, 'approve');
    }

    /**
     * Pay a supplier or book a refund received from one.
     */
    public function recordPayment(User $user): bool
    {
        return $this->allows($user, 'recordPayment');
    }

    /**
     * Freight, duty and other landed costs, which change unit cost on receipt.
     */
    public function manageAdditionalCost(User $user): bool
    {
        return $this->allows($user, 'manageAdditionalCost');
    }
}
