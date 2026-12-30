<?php

namespace App\Livewire\Ops\Issues;

use App\Livewire\Ops\Concerns\WithTable;
use App\Models\Ops\Issue;
use App\Services\Ops\Issues;
use Livewire\Attributes\{Computed, Layout, On, Title, Url};
use Livewire\Component;

/**
 * Issues (sidebar): every issue on parcels, orders, batches, products… — follow up, assign, resolve.
 * Raised from the ⋯ menus (Parcels, Orders, Batches, Products) or "New issue" here; the modals are Issues\Manager.
 */
#[Layout('layouts.ops', ['module' => 'Issues', 'title' => 'Issues'])]
#[Title('Issues')]
class Index extends Component
{
    use WithTable;

    public const VIEWS = ['open' => 'Open', 'in_progress' => 'In progress', 'mine' => 'Assigned to me', 'receive' => 'Checked at return', 'resolved' => 'Resolved', 'closed' => 'Closed', 'all' => 'All'];

    #[Url(except: 'open')] public string $view = 'open';
    #[Url(except: '')] public string $type = '';
    #[Url(except: '')] public string $kind = '';       // subject: parcel | order | batch …
    #[Url(except: '')] public string $priority = '';
    public ?int $openOnLoad = null;                     // ?open=12 (notification link)
    public string $bulkSolution = '';

    public function mount(): void
    {
        if (! array_key_exists($this->view, self::VIEWS)) $this->view = 'open';
        $this->openOnLoad = (int) request('open') ?: null;
    }

    public function updated($name): void
    {
        if (in_array($name, ['view', 'type', 'kind', 'priority'])) { $this->resetPage(); $this->selected = []; }
    }

    #[On('issues-updated')]
    public function refresh(): void { unset($this->rows, $this->counts); }

    protected function base()
    {
        return Issue::query()
            ->when($this->type, fn ($q, $t) => $q->where(fn ($w) => $w->where('type', $t)->orWhereJsonContains('types', $t)))
            ->when($this->priority, fn ($q, $p) => $q->where('priority', $p))
            ->when($this->kind && isset(Issue::SUBJECTS[$this->kind]), fn ($q) => $q->where('subject_type', Issue::SUBJECTS[$this->kind]))
            ->when(trim($this->search), function ($q, $s) {
                $s = trim($s); $num = ltrim($s, '#');
                $q->where(fn ($q) => $q->where('code', 'like', "%$s%")->orWhere('title', 'like', "%$s%")->orWhere('description', 'like', "%$s%")
                    ->orWhereHas('shipment', fn ($p) => $p->where('code', $s)->orWhere('tracking', $s)->orWhere('consignment_id', $s))
                    ->orWhereHas('order', fn ($o) => $o->where('number', 'like', "%$num%")->orWhere('ship_phone', 'like', "%$s%")->orWhere('ship_name', 'like', "%$s%")));
            });
    }

    protected function applyView($q, string $v)
    {
        return match ($v) {
            'open' => $q->open(),
            'in_progress', 'resolved', 'closed' => $q->where('status', $v),
            'mine' => $q->open()->where('assigned_to', auth()->id()),
            'receive' => $q->open()->where('check_on_receive', true),
            default => $q,
        };
    }

    #[Computed] public function counts(): array { return collect(self::VIEWS)->map(fn ($_, $k) => $this->applyView($this->base(), $k)->count())->all(); }

    #[Computed]
    public function rows()
    {
        return $this->dateRange($this->applyView($this->base(), $this->view), 'created_at')
            ->with('subject', 'reporter:id,name', 'assignee:id,name', 'order:id,number')
            ->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END")->latest('id')->paginate($this->perPage);
    }

    public function setStatusSelected(string $status, Issues $svc): void
    {
        abort_unless(array_key_exists($status, config('ops.issue_status')), 422);
        if ($status === 'resolved' && trim($this->bulkSolution) === '') { $this->toast('Write the solution first', 'bad'); return; }
        $n = 0;
        foreach (Issue::whereIn('id', $this->selected)->get() as $i) { if ($i->status !== $status) { $svc->setStatus($i, $status, $this->bulkSolution ?: null); $n++; } }
        $this->selected = []; $this->bulkSolution = ''; $this->refresh();
        $this->toast("$n issue".($n === 1 ? '' : 's').' → '.config("ops.issue_status.$status.0"));
    }

    public function render() { return view('livewire.ops.issues.index'); }
}
