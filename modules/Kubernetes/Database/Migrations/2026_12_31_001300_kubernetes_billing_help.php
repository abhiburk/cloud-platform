<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A Kubernetes help topic and the article on how clusters are billed (staff edit or unpublish it in admin). */
return new class extends Migration
{
    public function up(): void
    {
        $topic = DB::table('help_topics')->where('slug', 'kubernetes')->value('id');
        if ($topic === null) {
            $topic = (string) Str::uuid7();
            DB::table('help_topics')->insert(['id' => $topic, 'slug' => 'kubernetes', 'name' => 'Kubernetes', 'ticket_category' => 'machines',
                'sort' => (int) DB::table('help_topics')->max('sort') + 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        if (DB::table('help_articles')->where('slug', 'kubernetes-billing')->exists()) {
            return;
        }
        DB::table('help_articles')->insert(['id' => (string) Str::uuid7(), 'topic_id' => $topic, 'slug' => 'kubernetes-billing',
            'title' => 'How Kubernetes clusters are billed', 'summary' => 'By the hour: the cluster, each node while it runs, their disks and the IP, including nodes added by scaling or autoscaling.',
            'body' => <<<'MD'
A Kubernetes cluster is billed **by the hour**, before tax, for what it actually runs:

- **The cluster** (if there is a cluster fee), from when it first runs until you delete it.
- **Each node**, control plane and workers, as a machine on the cluster's plan: from when the node joins until it leaves.
- **Each node's disk** (for plans without one), per GB, with its node.
- **The cluster's public IP**, from when it first runs until you delete it.

## Scaling

When you add workers, each new node is billed from when it joins. When you remove workers (or one chosen node on the
**Instances** tab), each stops being billed when it leaves. The **Scale** dialog shows the cost now and after, per hour
and about a month. Changing the node plan bills every node at the new plan's rate from the change.

## Autoscaling

With autoscaling on, Kubernetes adds workers when your pods can't be scheduled and removes idle ones, between the
minimum and maximum you choose. You pay only for the hours each node runs: each hour costs between the rate at the
minimum and the rate at the maximum workers, never more. The **Autoscaling** dialog and the cluster's **Billing** tab
show both rates.

*Example:* nodes cost ₹1.30 an hour each with their disks. If the autoscaler runs 2 extra workers for 3½ hours, they
add 2 × 3.5 × ₹1.30 = ₹9.10.

## Where to see it

- The cluster's **Billing** tab: each part's rate, a month, what was charged since your last invoice, and every node
  billed in that time, including nodes that have since been removed.
- **Billing → Subscriptions**: one line per cluster.
- Your invoice groups the cluster's charges under it.

A **stopped** cluster is still billed (its nodes, disks and address stay reserved). **Deleting** it ends every charge.
MD,
            'is_published' => true, 'sort' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('help_articles')->where('slug', 'kubernetes-billing')->delete();
    }
};
