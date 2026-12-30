<?php

namespace App\Livewire\Ops\Issues;

use App\Models\Ops\{Issue, Shipment};
use App\Models\User;
use App\Services\Ops\Issues;
use Livewire\Attributes\{Computed, On};
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * One per page (layouts.ops): the "Create issue" and "Issue" modals for every Ops screen.
 *   $dispatch('issue-create', { type: 'parcel', id: 5 })   raise an issue on a parcel / order / batch / product… (Issue::SUBJECTS)
 *   $dispatch('issue-create', {})                          pick what it is about by typing / scanning a code
 *   $dispatch('issue-open', { id: 12 })                    view, note, assign, resolve
 * After any change it dispatches 'issues-updated' so lists on the page refresh.
 */
class Manager extends Component
{
    use WithFileUploads;

    public ?string $subjectKey = null;
    public ?int $subjectId = null;
    public string $scope = 'self';          // parcel subject: self (this parcel) | order (the whole order)
    public string $code = '';               // no subject yet: typed / scanned code
    public array $f = [];
    public array $photos = [];

    public ?int $viewId = null;
    public string $noteText = '';
    public string $resolution = '';

    protected const BLANK = ['types' => [], 'priority' => 'normal', 'description' => '', 'check_on_receive' => true, 'assigned_to' => ''];

    #[Computed] public function subject() { return $this->subjectKey && $this->subjectId ? Issues::subject($this->subjectKey, $this->subjectId) : null; }
    #[Computed] public function current(): ?Issue { return $this->viewId ? Issue::with('subject', 'reporter:id,name', 'assignee:id,name', 'resolver:id,name', 'notes.user:id,name', 'shipment:id,code,order_id', 'order:id,number')->find($this->viewId) : null; }
    #[Computed] public function staff() { return User::where(fn ($q) => $q->where('role', 'admin')->orWhereNotNull('ops_role'))->where('is_active', true)->orderBy('name')->pluck('name', 'id'); }

    /** open issues already on what is picked, so staff don't raise the same thing twice */
    #[Computed] public function existing()
    {
        $s = $this->subject; if (! $s) return collect();
        $q = Issue::open()->with('subject');
        $q = match ($this->subjectKey) {
            'parcel' => $q->forParcel($s),
            'order' => $q->forOrder($s->id),
            default => $q->where('subject_type', $s->getMorphClass())->where('subject_id', $s->getKey()),
        };
        return $q->latest('id')->limit(10)->get();
    }

    #[On('issue-create')]
    public function create(?string $type = null, ?int $id = null): void
    {
        $this->resetErrorBag(); $this->reset('code', 'photos', 'scope');
        $this->f = self::BLANK;
        $this->subjectKey = $type && isset(Issue::SUBJECTS[$type]) ? $type : null; $this->subjectId = $this->subjectKey ? $id : null;
        unset($this->subject, $this->existing);
        if ($this->subjectKey && ! $this->subject) { $this->dispatch('toast', message: 'Not found', type: 'bad'); return; }
        $this->dispatch('open-modal', name: 'issue-form');
    }

    public function find(): void
    {
        $hit = Issues::resolve($this->code);
        if (! $hit) { $this->addError('code', 'Nothing found for “'.$this->code.'” — parcel, tracking, order no., batch, SKU or return code'); return; }
        [$this->subjectKey, $m] = $hit; $this->subjectId = $m->getKey(); $this->scope = 'self';
        $this->resetErrorBag('code'); unset($this->subject, $this->existing);
    }

    public function clearSubject(): void { $this->reset('subjectKey', 'subjectId', 'scope'); unset($this->subject, $this->existing); }

    public function save(Issues $svc): void
    {
        $subject = $this->subject;
        if (! $subject) { $this->addError('code', 'Pick what the issue is about first'); return; }
        $this->validate([
            'f.types' => 'required|array|min:1', 'f.types.*' => 'in:'.implode(',', array_keys(config('ops.issue_types'))),
            'f.priority' => 'required|in:'.implode(',', array_keys(config('ops.issue_priority'))),
            'f.description' => 'nullable|max:2000',
            'f.assigned_to' => 'nullable|exists:users,id', 'photos.*' => 'image|max:4096',
        ], ['f.types.required' => 'Pick at least one reason.']);
        // parcel issue raised "for the whole order" → it belongs to the order (shown on every parcel of it)
        if ($this->subjectKey === 'parcel' && $this->scope === 'order') $subject = $subject->order ?? $subject;
        // "Parcel lost" raised by an admin marks the parcel lost; from other staff it is only a report
        $lost = in_array('lost', $this->f['types'], true) && Issues::canMarkLost() ? Issues::lostParcel($subject) : null;
        if ($lost && ($why = Issues::lostBlocked($lost))) { $this->addError('f.types', $why); return; }
        $data = $this->f;
        $data['title'] = Issue::typeLabels($data['types']);   // no title to type: the reasons name the issue
        $data['photos'] = collect($this->photos)->map->store('issues', 'public')->all();
        $issue = \Illuminate\Support\Facades\DB::transaction(function () use ($svc, $subject, $data, $lost) {
            $issue = $svc->create($subject, $data);
            if ($lost) $svc->markLost($lost, $issue);
            return $issue;
        });
        if (in_array($issue->priority, ['high', 'urgent'])) ops_notify('issue', 'Issue '.$issue->code.' ('.$issue->priority.') on '.$issue->subject_label.': '.$issue->title, route('ops.issues.index', ['open' => $issue->id]));
        $this->closeModal('issue-form');
        $this->dispatch('issues-updated');
        $this->dispatch('toast', message: 'Issue '.$issue->code.' opened on '.$issue->subject_label.($lost ? ' · '.$lost->code.' marked lost' : ''));
    }

    // ── one issue

    #[On('issue-open')]
    public function view(int $id): void
    {
        $this->viewId = $id; $this->reset('noteText', 'resolution'); $this->resetErrorBag(); unset($this->current);
        if (! $this->current) { $this->dispatch('toast', message: 'Issue not found', type: 'bad'); return; }
        $this->dispatch('open-modal', name: 'issue-view');
    }

    public function addNote(Issues $svc): void
    {
        $this->validate(['noteText' => 'required|max:1000'], ['noteText.required' => 'Write a note first.']);
        $svc->note($this->current, 'note', $this->noteText);
        $this->noteText = ''; $this->changed('Note added');
    }

    public function setStatus(string $status, Issues $svc): void
    {
        $i = $this->current; abort_unless($i, 404);
        if ($status === 'resolved' && trim($this->resolution) === '' && ! $i->resolution) { $this->addError('resolution', 'Write how it was solved.'); return; }
        $svc->setStatus($i, $status, $this->resolution ?: null);
        $this->resolution = ''; $this->changed($i->code.' → '.config("ops.issue_status.$status.0"));
    }

    public function assign(?string $userId, Issues $svc): void
    {
        $i = $this->current; abort_unless($i, 404);
        $uid = $userId ? (int) $userId : null;
        if ($uid && ! $this->staff->has($uid)) return;
        $i->update(['assigned_to' => $uid]);
        $svc->note($i, 'note', $uid ? 'Assigned to '.$this->staff[$uid] : 'Unassigned');
        $this->changed($uid ? 'Assigned to '.$this->staff[$uid] : 'Unassigned');
    }

    public function toggleReceiveCheck(Issues $svc): void
    {
        $i = $this->current; abort_unless($i && in_array($i->subject_key, ['parcel', 'order'], true), 404);
        $i->update(['check_on_receive' => ! $i->check_on_receive]);
        $svc->note($i, 'note', $i->check_on_receive ? 'Will be shown when the parcel comes back' : 'Not shown when the parcel comes back');
        $this->changed('Saved');
    }

    protected function changed(string $msg): void { unset($this->current); $this->dispatch('issues-updated'); $this->dispatch('toast', message: $msg); }

    /** close only this modal (a plain 'close-modal' closes every modal, e.g. the parcel modal under it) */
    protected function closeModal(string $name): void { $this->js('window.dispatchEvent(new CustomEvent("close-modal", { detail: '.json_encode($name).' }))'); }

    public function render() { return view('livewire.ops.issues.manager'); }
}
