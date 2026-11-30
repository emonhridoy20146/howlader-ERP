<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class GoodsReceiptPolicy extends BaseModelPolicy
{
    public function post(User $user): bool
    {
        return $this->allows($user, 'post');
    }

    /**
     * Staff edit only drafts; a posted receipt is stock already.
     */
    public function update(User $user, Model $model): bool
    {
        return $model->status === 'draft' && $this->allows($user, 'update');
    }

    /**
     * Deleting a posted receipt rolls stock back, so only an admin (who
     * passes before()) may do it; staff may delete their own drafts.
     */
    public function delete(User $user, Model $model): bool
    {
        return $model->status === 'draft' && $this->allows($user, 'delete');
    }
}
