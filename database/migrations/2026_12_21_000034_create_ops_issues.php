<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Issues — one table for problems on anything: a parcel, an order, a batch, a product, a variant, a purchase, a customer, a return…
 *   subject_type / subject_id   what the issue is about (polymorphic)
 *   order_id / shipment_id      filled for parcel and order issues, so a scanned parcel finds its own issues AND its order's
 *   check_on_receive            show it (and ask "receive or deny") when the parcel comes back from the courier
 * ops_issue_notes is the issue's timeline: notes, status changes, received / denied at a return.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ops_issues', function (Blueprint $t) {
            $t->id(); $t->string('code', 20)->unique();                               // IS-1001
            $t->morphs('subject');
            $t->foreignId('order_id')->nullable()->constrained('ops_orders')->nullOnDelete();
            $t->foreignId('shipment_id')->nullable()->constrained('ops_shipments')->nullOnDelete();
            $t->string('type', 24)->index();                                         // config('ops.issue_types')
            $t->string('priority', 10)->default('normal');                           // low | normal | high | urgent
            $t->string('status', 12)->default('open')->index();                      // open | in_progress | resolved | closed
            $t->string('title', 160);
            $t->text('description')->nullable();
            $t->boolean('check_on_receive')->default(true);
            $t->json('photos')->nullable();
            $t->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('resolved_at')->nullable();
            $t->string('resolution', 500)->nullable();
            $t->timestamps();
            $t->index(['order_id', 'status']); $t->index(['shipment_id', 'status']);
        });
        Schema::create('ops_issue_notes', function (Blueprint $t) {
            $t->id(); $t->foreignId('issue_id')->constrained('ops_issues')->cascadeOnDelete();
            $t->string('kind', 12)->default('note');                                 // created | note | status | received | denied
            $t->string('body', 1000);
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_issue_notes');
        Schema::dropIfExists('ops_issues');
    }
};
