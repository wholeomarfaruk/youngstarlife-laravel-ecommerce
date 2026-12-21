<?php

namespace App\Models\Ops;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of an issue's timeline (created · note · status · received · denied). */
class IssueNote extends OpsModel
{
    protected $guarded = [];
    public $timestamps = false;
    protected $casts = ['created_at' => 'datetime'];

    public const KINDS = ['created' => ['Opened', 'info'], 'note' => ['Note', 'mute'], 'status' => ['Status', 'info'], 'received' => ['Received', 'ok'], 'denied' => ['Denied', 'bad']];

    public function issue(): BelongsTo { return $this->belongsTo(Issue::class); }
    public function user(): BelongsTo { return $this->belongsTo(\App\Models\User::class); }
}
