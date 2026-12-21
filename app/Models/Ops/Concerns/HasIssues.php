<?php

namespace App\Models\Ops\Concerns;

use App\Models\Ops\Issue;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** Anything an issue can be raised on (parcel, order, batch, product…): $model->issues, $model->openIssues. */
trait HasIssues
{
    public function issues(): MorphMany { return $this->morphMany(Issue::class, 'subject')->latest('id'); }
    public function openIssues(): MorphMany { return $this->issues()->open(); }
}
