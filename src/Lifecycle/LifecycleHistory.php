<?php

namespace ElgiborSolution\Support\Lifecycle;

use Illuminate\Database\Eloquent\Model;

/**
 * One row of `elgibor_lifecycle_history`, written by every transition. Read it with $model->lifecycleHistory().
 *
 * @property int $id
 * @property string $tenant
 * @property string $subject_type
 * @property string $subject_id
 * @property string $field
 * @property string $action
 * @property string|null $from_state
 * @property string $to_state
 * @property string|null $reason
 * @property string|null $actor_type
 * @property string|null $actor_id
 * @property \Illuminate\Support\Carbon $created_at
 */
class LifecycleHistory extends Model
{
    public const TABLE = 'elgibor_lifecycle_history';

    public const UPDATED_AT = null;

    protected $table = self::TABLE;

    protected $guarded = ['*'];

    protected $casts = ['id' => 'integer', 'created_at' => 'datetime'];
}
