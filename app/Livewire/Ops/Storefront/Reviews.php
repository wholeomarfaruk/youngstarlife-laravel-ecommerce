<?php

namespace App\Livewire\Ops\Storefront;

use App\Models\Slide;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Intervention\Image\Laravel\Facades\Image;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Ops → Storefront → Customer reviews: the review screenshots on Home, product pages and /reviews (table `slides`,
 * files in public/storage/images/slides + /thumbnails — same place the old admin kept them).
 */
class Reviews extends Component
{
    use WithFileUploads, WithPagination;

    public array $uploads = [];
    public array $selected = [];

    protected const DIR = 'storage/images/slides/';

    #[Computed] public function reviews() { return Slide::orderByDesc('id')->paginate(48, pageName: 'rp'); }
    #[Computed] public function counts(): array { return ['all' => Slide::count(), 'on' => Slide::where('status', 1)->count()]; }

    public function updatedUploads(): void
    {
        $this->validate(['uploads.*' => 'image|mimes:jpg,jpeg,png,webp|max:8192'], ['uploads.*.max' => 'Each image must be 8 MB or smaller.']);
        foreach ([self::DIR, self::DIR.'thumbnails/'] as $d) File::ensureDirectoryExists(public_path($d), 0755);
        foreach ($this->uploads as $file) {
            $name = now()->format('YmdHis').'-'.Str::lower(Str::random(6)).'.jpg';
            Image::read($file->getRealPath())->scaleDown(1000, 1000)->toJpeg(75)->save(public_path(self::DIR.$name));
            Image::read($file->getRealPath())->scaleDown(400, 400)->toJpeg(70)->save(public_path(self::DIR.'thumbnails/'.$name));
            Slide::forceCreate(['title' => '', 'image' => $name, 'status' => 1]);
        }
        $n = count($this->uploads);
        $this->uploads = [];
        $this->changed("Added $n review".($n === 1 ? '' : 's'));
    }

    public function toggle(int $id): void
    {
        $s = Slide::findOrFail($id);
        $s->forceFill(['status' => $s->status ? 0 : 1])->save();
        $this->changed($s->status ? 'Review shown on the website' : 'Review hidden');
    }

    public function delete(int $id): void { $this->remove([$id]); }
    public function deleteSelected(): void { $this->remove(array_map('intval', $this->selected)); }

    protected function remove(array $ids): void
    {
        $rows = Slide::whereIn('id', $ids)->get();
        foreach ($rows as $s) {
            File::delete([public_path(self::DIR.$s->image), public_path(self::DIR.'thumbnails/'.$s->image)]);
            $s->delete();
        }
        $this->selected = [];
        $this->changed('Deleted '.$rows->count().' review'.($rows->count() === 1 ? '' : 's'));
    }

    protected function changed(string $msg): void
    {
        cache()->forget('pp:reviews');   // product-page reviews block (HomeController)
        unset($this->reviews, $this->counts);
        ops_log('Storefront reviews · '.$msg);
        $this->dispatch('toast', message: $msg);
    }

    public function render() { return view('livewire.ops.storefront.reviews'); }
}
