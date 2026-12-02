<?php

namespace Modules\Employee\Services;

use Modules\Employee\Models\CustomFieldAnswer;
use Modules\Employee\Models\CustomFieldDefinition;
use Modules\Employee\Models\Qualification;
use Modules\Employee\Models\WorkerQualification;

/**
 * Keeps a company's Skills questions and the qualification catalog in step, so a
 * skill is defined in ONE place (Worker settings) and still works as a shift
 * requirement:
 *
 *  - every Skills question has a linked Qualification (same name, expiry and
 *    "needs confirmation" settings) — that is what the event form's
 *    "Required qualifications" list shows;
 *  - a select / multi-select skill also gets one qualification per option ("Mathematic: Algebra"),
 *    so an event can require a single branch; a worker who picks the option holds it (and the
 *    skill itself);
 *  - a worker's answer to the question is their claim: a real "yes" creates the
 *    WorkerQualification (source self_declared), "no"/blank removes it. The shift
 *    checks keep reading worker_qualifications exactly as before — they don't
 *    know custom fields exist.
 *
 * A question only the company answers ("internal") is recorded as a company grant
 * and counts at once. A grant the company made another way (or verified from a
 * document) is never touched here.
 */
class SkillQualificationSync
{
    /** Create/refresh the qualification of one question, then re-read its answers. */
    public function syncDefinition(CustomFieldDefinition $definition): void
    {
        $linked = Qualification::where('custom_field_definition_id', $definition->id)->first();

        if ($definition->category !== 'skill') {
            // Moved out of Skills: stop following it, keep the qualification as a plain one.
            if ($linked) {
                Qualification::where('parent_qualification_id', $linked->id)->delete();
                $linked->update(['custom_field_definition_id' => null]);
            }

            return;
        }

        $internal = ! $definition->visible_to_worker;
        $attributes = [
            'requires_expiry' => (bool) $definition->has_expiry,
            'filled_by' => $internal ? 'company' : 'worker',
            'visible_to_worker' => ! $internal,
            'requires_verification' => (bool) $definition->requires_verification,
        ];

        if (! $linked) {
            // A catalog entry with the same name that nobody follows yet (e.g. "Driving
            // licence" from before this link) is adopted, so existing shifts keep working.
            $linked = Qualification::where('name', $definition->label)->whereNull('custom_field_definition_id')->whereNull('parent_qualification_id')->first();
            $linked ??= new Qualification;
            $attributes['custom_field_definition_id'] = $definition->id;
        }

        $linked->fill($attributes + ['name' => $this->uniqueName($definition->label, $linked->id)]);
        $linked->save();

        // Claims already waiting follow the new setting (same rule as QualificationController::update).
        if ($linked->wasChanged('requires_verification') && ! $internal) {
            WorkerQualification::where('qualification_id', $linked->id)
                ->where('source', 'self_declared')
                ->whereNull('verified_by')
                ->update(['is_verified' => ! $linked->requires_verification]);
        }

        $this->syncOptions($definition, $linked);

        CustomFieldAnswer::where('custom_field_definition_id', $definition->id)
            ->get()
            ->each(fn (CustomFieldAnswer $answer) => $this->syncAnswer($answer, $definition));
    }

    /**
     * The sub-branches of a skill (the options of a select / multi-select question): each one is a
     * qualification of its own ("Mathematic: Algebra"), so an event can ask for one branch only. A branch
     * that no longer exists is removed together with the requirements and claims that pointed at it.
     */
    private function syncOptions(CustomFieldDefinition $definition, Qualification $parent): void
    {
        $options = in_array($definition->field_type, ['select', 'multi_select'], true)
            ? collect($definition->options ?? [])->map(fn ($o) => trim((string) $o))->filter()->unique()->values()
            : collect();

        Qualification::where('parent_qualification_id', $parent->id)
            ->whereNotIn('option_value', $options->all())
            ->delete();

        foreach ($options as $option) {
            $child = Qualification::where('parent_qualification_id', $parent->id)->where('option_value', $option)->first()
                ?? new Qualification(['parent_qualification_id' => $parent->id, 'option_value' => $option]);

            $child->fill([
                'name' => $this->uniqueName("{$parent->name}: {$option}", $child->id),
                'requires_expiry' => $parent->requires_expiry,
                'filled_by' => $parent->filled_by,
                'visible_to_worker' => $parent->visible_to_worker,
                'requires_verification' => $parent->requires_verification,
            ]);
            $child->save();

            if ($child->wasChanged('requires_verification') && $parent->filled_by === 'worker') {
                WorkerQualification::where('qualification_id', $child->id)
                    ->where('source', 'self_declared')
                    ->whereNull('verified_by')
                    ->update(['is_verified' => ! $child->requires_verification]);
            }
        }
    }

    /** The branches of a skill's qualification. */
    private function branches(Qualification $parent)
    {
        return Qualification::where('parent_qualification_id', $parent->id)->get();
    }

    /** A question was deleted: its qualification goes too (shift requirements and claims with it). */
    public function forgetDefinition(CustomFieldDefinition $definition): void
    {
        Qualification::where('custom_field_definition_id', $definition->id)->delete();
    }

    /** One worker's answer → their claim (create, update or remove). */
    public function syncAnswer(CustomFieldAnswer $answer, ?CustomFieldDefinition $definition = null): void
    {
        $definition ??= $answer->fieldDefinition;
        if (! $definition || $definition->category !== 'skill') {
            return;
        }

        $qualification = Qualification::where('custom_field_definition_id', $definition->id)->first();
        if (! $qualification) {
            $this->syncDefinition($definition); // creates it and re-reads the answers, this one included

            return;
        }

        $internal = ! $definition->visible_to_worker;
        $picked = $this->pickedOptions($definition, $answer->value);

        $this->applyClaim($answer, $qualification, $internal, $this->claims($definition, $answer->value));

        foreach ($this->branches($qualification) as $branch) {
            $this->applyClaim($answer, $branch, $internal, in_array($branch->option_value, $picked, true));
        }
    }

    /** One qualification of the skill: create/update the worker's claim to it, or remove it. */
    private function applyClaim(CustomFieldAnswer $answer, Qualification $qualification, bool $internal, bool $claimed): void
    {
        $row = WorkerQualification::where('worker_id', $answer->worker_id)
            ->where('qualification_id', $qualification->id)
            ->first();

        // Granted or verified by the company another way: not ours to change.
        $ours = $internal ? ['self_declared', 'company_granted'] : ['self_declared'];
        if ($row && ! in_array($row->source, $ours, true)) {
            return;
        }

        if (! $claimed) {
            $row?->delete();

            return;
        }

        $validUntil = $qualification->requires_expiry ? $answer->valid_until?->toDateString() : null;
        $changed = ! $row || $row->valid_until?->toDateString() !== $validUntil;
        $actor = auth()->id();

        $row ??= new WorkerQualification(['worker_id' => $answer->worker_id, 'qualification_id' => $qualification->id]);
        $row->fill([
            'source' => $internal ? 'company_granted' : 'self_declared',
            'granted_by' => $row->granted_by ?? $actor ?? $answer->worker_id,
            'granted_at' => $row->granted_at ?? now(),
            'valid_until' => $validUntil,
        ]);

        // A new claim or a new date is (re)checked; an unchanged one keeps its status.
        if ($changed) {
            $row->is_verified = $internal ? true : ! $qualification->requires_verification;
            $row->verified_by = $internal ? $actor : null;
            $row->verified_at = $internal ? now() : null;
        }

        $row->save();
    }

    /** The options a worker ticked: one for a select, several for a multi-select, none otherwise. */
    private function pickedOptions(CustomFieldDefinition $definition, ?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }

        if ($definition->field_type === 'multi_select') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? array_map('strval', $decoded) : [];
        }

        return $definition->field_type === 'select' ? [trim($value)] : [];
    }

    /** An answer that was removed. */
    public function forgetAnswer(CustomFieldAnswer $answer): void
    {
        $definition = $answer->fieldDefinition;
        if (! $definition || $definition->category !== 'skill') {
            return;
        }

        $qualification = Qualification::where('custom_field_definition_id', $definition->id)->first();
        if (! $qualification) {
            return;
        }

        $sources = $definition->visible_to_worker ? ['self_declared'] : ['self_declared', 'company_granted'];

        WorkerQualification::where('worker_id', $answer->worker_id)
            ->whereIn('qualification_id', $this->branches($qualification)->pluck('id')->push($qualification->id))
            ->whereIn('source', $sources)
            ->delete();
    }

    /** Is the answer a real "yes"? Boolean only when "true"; anything else when not blank. */
    private function claims(CustomFieldDefinition $definition, ?string $value): bool
    {
        if ($definition->field_type === 'boolean') {
            return $value === 'true';
        }

        if ($value === null || trim($value) === '') {
            return false;
        }

        if ($definition->field_type === 'multi_select') {
            $decoded = json_decode($value, true);

            return is_array($decoded) && count($decoded) > 0;
        }

        return true;
    }

    /** Qualification names are unique: "Mathematic", then "Mathematic (2)" if that is taken. */
    private function uniqueName(string $label, ?int $exceptId): string
    {
        $name = $label;
        $n = 2;

        while (Qualification::where('name', $name)->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->exists()) {
            $name = "{$label} ({$n})";
            $n++;
        }

        return $name;
    }
}
