<?php

namespace App\Livewire\Ops\Issues;

use App\Models\Ops\Issue;
use App\Services\Ops\Issues;
use Livewire\Attributes\{Computed, On};
use Livewire\Component;

/**
 * Issues card for any record — drop it on a page:
 *   <livewire:ops.issues.panel type="order" :subject-id="$order->id" :key="'issues-o'.$order->id" />
 * order → issues on the order and on its parcels · parcel → its own + its order's · anything else → issues raised on it.
 */
class Panel extends Component
{
    public string $type;
    public int $subjectId;
    public bool $all = false;   // show resolved / closed too

    /** issues of the record (null when it no longer exists) */
    protected function query()
    {
        $m = Issues::subject($this->type, $this->subjectId);
        if (! $m) return null;
        return match ($this->type) {
            'order' => Issue::forOrder($m->id),
            'parcel' => Issue::forParcel($m),
            default => Issue::where('subject_type', $m->getMorphClass())->where('subject_id', $m->getKey()),
        };
    }

    #[Computed] public function issues() { return $this->query()?->with('reporter:id,name', 'subject')->when(! $this->all, fn ($q) => $q->open())->latest('id')->limit(30)->get() ?? collect(); }
    #[Computed] public function closedCount(): int { return $this->query()?->whereNotIn('status', Issue::OPEN)->count() ?? 0; }

    #[On('issues-updated')]
    public function refresh(): void { unset($this->issues, $this->closedCount); }

    public function render() { return view('livewire.ops.issues.panel'); }
}
