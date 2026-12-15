<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tags replace machine groups and machine labels. A group becomes a tag with
 * the same name, a label becomes a scoped tag "key:value", a group's policy
 * becomes a "tag" rule on that policy, and status pages and pending join
 * commands point at the new tags.
 */
return new class extends Migration
{
    private const COLORS = ['gray', 'red', 'orange', 'amber', 'green', 'teal', 'blue', 'indigo', 'purple', 'pink'];

    // A legacy label allows a 40-character key, a colon, and a 100-character value.
    private const MAX_NAME = 141;

    /** @var array<string, int> tag ids by "workspace|key" */
    private array $tags = [];

    public function up(): void
    {
        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', self::MAX_NAME);
            $table->string('key', self::MAX_NAME);
            $table->string('color', 20)->default('gray');
            $table->string('description', 200)->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'key']);
        });

        Schema::create('taggables', function (Blueprint $table) {
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->string('taggable_type', 30);
            $table->unsignedBigInteger('taggable_id');
            $table->primary(['tag_id', 'taggable_type', 'taggable_id']);
            $table->index(['taggable_type', 'taggable_id']);
        });

        Schema::table('machine_policies', function (Blueprint $table) {
            $table->unsignedInteger('position')->default(0);
        });

        Schema::table('workspace_status_pages', function (Blueprint $table) {
            $table->json('tags')->nullable();
        });

        $this->moveGroupsAndLabels();

        Schema::table('machines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('machine_group_id');
        });
        Schema::table('machines', function (Blueprint $table) {
            $table->dropColumn('labels');
        });
        Schema::table('daemon_enrolments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('machine_group_id');
        });
        Schema::table('workspace_status_pages', function (Blueprint $table) {
            $table->dropColumn('machine_groups');
        });
        Schema::dropIfExists('machine_groups');
    }

    public function down(): void
    {
        Schema::create('machine_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->foreignId('machine_policy_id')->nullable()->constrained('machine_policies')->nullOnDelete();
            $table->timestamps();
        });
        Schema::table('machines', function (Blueprint $table) {
            $table->foreignId('machine_group_id')->nullable()->constrained()->nullOnDelete();
            $table->json('labels')->nullable();
        });
        Schema::table('daemon_enrolments', function (Blueprint $table) {
            $table->foreignId('machine_group_id')->nullable()->constrained('machine_groups')->nullOnDelete();
        });
        Schema::table('workspace_status_pages', function (Blueprint $table) {
            $table->json('machine_groups')->nullable();
        });

        // Scoped tags on machines go back to labels; the rest is not restored.
        foreach (DB::table('taggables')->join('tags', 'tags.id', '=', 'taggables.tag_id')
            ->where('taggable_type', 'machine')->orderBy('taggables.taggable_id')
            ->get(['taggables.taggable_id', 'tags.name']) as $row) {
            [$key, $value] = array_pad(explode(':', (string) $row->name, 2), 2, '');
            if ($key === '' || $value === '') {
                continue;
            }
            $labels = json_decode((string) DB::table('machines')->where('id', $row->taggable_id)->value('labels'), true) ?: [];
            $labels[mb_substr($key, 0, 40)] = $value;
            DB::table('machines')->where('id', $row->taggable_id)->update(['labels' => json_encode($labels)]);
        }

        // Policy rules and pending join commands can't keep tag ids that
        // won't exist after this: scoped tags go back to labels, the rest go.
        $names = DB::table('tags')->pluck('name', 'id');
        $label = function (mixed $id) use ($names): ?array {
            [$key, $value] = array_pad(explode(':', (string) ($names[(int) $id] ?? ''), 2), 2, '');

            return trim($key) === '' || trim($value) === '' ? null : [mb_substr(trim($key), 0, 40), trim($value)];
        };
        foreach (DB::table('machine_policies')->whereNotNull('applies_to')->get(['id', 'applies_to']) as $policy) {
            $rules = json_decode((string) $policy->applies_to, true) ?: [];
            $next = [];
            foreach ($rules as $rule) {
                if (($rule['field'] ?? null) === 'tag') {
                    $pair = $label($rule['value'] ?? null);
                    if ($pair === null) {
                        continue;
                    }
                    $rule = ['field' => 'label:'.$pair[0], 'value' => $pair[1]];
                }
                $next[] = $rule;
            }
            if ($next !== $rules) {
                DB::table('machine_policies')->where('id', $policy->id)->update(['applies_to' => $next === [] ? null : json_encode($next)]);
            }
        }
        foreach (DB::table('daemon_enrolments')->whereNull('used_at')->whereNotNull('metadata')->get(['id', 'metadata']) as $enrolment) {
            $metadata = json_decode((string) $enrolment->metadata, true) ?: [];
            if (! array_key_exists('tags', $metadata)) {
                continue;
            }
            foreach (is_array($metadata['tags']) ? $metadata['tags'] : [] as $id) {
                if (($pair = $label($id)) !== null) {
                    $metadata['labels'][$pair[0]] = $pair[1];
                }
            }
            unset($metadata['tags']);
            DB::table('daemon_enrolments')->where('id', $enrolment->id)->update(['metadata' => $metadata === [] ? null : json_encode($metadata)]);
        }

        Schema::table('workspace_status_pages', function (Blueprint $table) {
            $table->dropColumn('tags');
        });
        Schema::table('machine_policies', function (Blueprint $table) {
            $table->dropColumn('position');
        });
        Schema::dropIfExists('taggables');
        Schema::dropIfExists('tags');
    }

    private function moveGroupsAndLabels(): void
    {
        /** @var array<int, int> $groupTags tag id by group id */
        $groupTags = [];
        /** @var array<int, true> $grouped policies a group pointed at */
        $grouped = [];
        /** @var array<int, int> $copies the policy its groups' tag rules go on, by policy id: itself or a copy */
        $copies = [];

        foreach (DB::table('machine_groups')->orderBy('id')->get() as $group) {
            $tag = $this->tag((int) $group->workspace_id, (string) $group->name);
            $groupTags[(int) $group->id] = $tag;

            $machineIds = DB::table('machines')->where('machine_group_id', $group->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $machineIds = array_values($machineIds);
            $this->attach($tag, $machineIds);

            if ($group->machine_policy_id !== null) {
                $policy = DB::table('machine_policies')->where('id', $group->machine_policy_id)->first();
                if ($policy !== null && ! $policy->is_default) {
                    $target = $this->groupPolicy($policy, $copies);
                    $rules = json_decode((string) DB::table('machine_policies')->where('id', $target)->value('applies_to'), true) ?: [];
                    $rules[] = ['field' => 'tag', 'value' => (string) $tag];
                    DB::table('machine_policies')->where('id', $target)->update(['applies_to' => json_encode(array_values($rules))]);
                    $grouped[$target] = true;
                }
            }
        }

        DB::table('machines')->whereNotNull('labels')->orderBy('id')->chunkById(200, function ($machines) {
            foreach ($machines as $machine) {
                $labels = json_decode((string) $machine->labels, true);
                foreach (is_array($labels) ? $labels : [] as $key => $value) {
                    if (! is_string($value) || trim($value) === '' || trim((string) $key) === '') {
                        continue;
                    }
                    $this->attach($this->tag((int) $machine->workspace_id, trim((string) $key).':'.trim($value)), [(int) $machine->id]);
                }
            }
        });

        foreach (DB::table('machine_policies')->whereNotNull('applies_to')->orderBy('id')->get() as $policy) {
            $rules = json_decode((string) $policy->applies_to, true) ?: [];
            $changed = false;
            foreach ($rules as $i => $rule) {
                $field = (string) ($rule['field'] ?? '');
                if (str_starts_with($field, 'label:')) {
                    $rules[$i] = ['field' => 'tag', 'value' => (string) $this->tag((int) $policy->workspace_id, substr($field, 6).':'.trim((string) ($rule['value'] ?? '')))];
                    $changed = true;
                }
            }
            if ($changed) {
                DB::table('machine_policies')->where('id', $policy->id)->update(['applies_to' => json_encode(array_values($rules))]);
            }
        }

        // A group's policy used to win over policies matched by a rule, so
        // those policies go first.
        foreach (DB::table('machine_policies')->distinct()->pluck('workspace_id') as $workspaceId) {
            $ids = DB::table('machine_policies')->where('workspace_id', $workspaceId)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id);
            $ordered = [...$ids->filter(fn (int $id) => isset($grouped[$id]))->values(), ...$ids->reject(fn (int $id) => isset($grouped[$id]))->values()];
            foreach ($ordered as $position => $id) {
                DB::table('machine_policies')->where('id', $id)->update(['position' => $position + 1]);
            }
        }

        foreach (DB::table('workspace_status_pages')->whereNotNull('machine_groups')->get(['id', 'machine_groups']) as $page) {
            $ids = array_values(array_unique(array_filter(array_map(fn ($id) => $groupTags[(int) $id] ?? null, json_decode((string) $page->machine_groups, true) ?: []))));
            DB::table('workspace_status_pages')->where('id', $page->id)->update(['tags' => $ids === [] ? null : json_encode($ids)]);
        }

        foreach (DB::table('daemon_enrolments')->whereNull('used_at')->where(fn ($q) => $q->whereNotNull('machine_group_id')->orWhereNotNull('metadata'))->get() as $enrolment) {
            $metadata = json_decode((string) $enrolment->metadata, true) ?: [];
            $tags = [];
            if ($enrolment->machine_group_id !== null && isset($groupTags[(int) $enrolment->machine_group_id])) {
                $tags[] = $groupTags[(int) $enrolment->machine_group_id];
            }
            foreach (is_array($metadata['labels'] ?? null) ? $metadata['labels'] : [] as $key => $value) {
                if (is_string($value) && trim($value) !== '') {
                    $tags[] = $this->tag((int) $enrolment->workspace_id, trim((string) $key).':'.trim($value));
                }
            }
            unset($metadata['labels']);
            if ($tags !== []) {
                $metadata['tags'] = array_values(array_unique($tags));
            }
            DB::table('daemon_enrolments')->where('id', $enrolment->id)->update(['metadata' => $metadata === [] ? null : json_encode($metadata)]);
        }

    }

    /**
     * The policy a group's tag rule goes on. A group's policy goes first, so
     * one that also has rules of its own (provider, region, tier, labels)
     * gets a copy for its groups: its own rules keep their place, and no
     * machine changes policy.
     *
     * @param  array<int, int>  $copies
     */
    private function groupPolicy(stdClass $policy, array &$copies): int
    {
        // Decided once per policy, before any group's rule is on it.
        if (isset($copies[(int) $policy->id])) {
            return $copies[(int) $policy->id];
        }
        $rules = json_decode((string) $policy->applies_to, true) ?: [];
        if ($rules === []) {
            return $copies[(int) $policy->id] = (int) $policy->id;
        }

        $base = mb_substr((string) $policy->name, 0, 48).' (groups)';
        $name = $base;
        for ($n = 2; DB::table('machine_policies')->where('workspace_id', $policy->workspace_id)->where('name', $name)->exists(); $n++) {
            $name = mb_substr($base, 0, 56).' '.$n;
        }
        $row = (array) $policy;
        unset($row['id']);

        return $copies[(int) $policy->id] = (int) DB::table('machine_policies')->insertGetId([
            ...$row,
            'name' => $name,
            'applies_to' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function tag(int $workspaceId, string $name): int
    {
        $name = mb_substr(trim(preg_replace('/\s+/u', ' ', $name) ?? $name), 0, self::MAX_NAME);
        $key = mb_strtolower($name);
        $cached = $this->tags[$workspaceId.'|'.$key] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        $id = DB::table('tags')->where('workspace_id', $workspaceId)->where('key', $key)->value('id')
            ?? DB::table('tags')->insertGetId([
                'workspace_id' => $workspaceId,
                'name' => $name,
                'key' => $key,
                'color' => self::COLORS[abs(crc32($key)) % count(self::COLORS)],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        return $this->tags[$workspaceId.'|'.$key] = (int) $id;
    }

    /** @param  list<int>  $machineIds */
    private function attach(int $tag, array $machineIds): void
    {
        foreach ($machineIds as $id) {
            DB::table('taggables')->insertOrIgnore(['tag_id' => $tag, 'taggable_type' => 'machine', 'taggable_id' => (int) $id]);
        }
    }
};
