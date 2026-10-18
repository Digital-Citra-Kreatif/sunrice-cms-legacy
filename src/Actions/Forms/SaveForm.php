<?php

declare(strict_types=1);

namespace Sunrice\Actions\Forms;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Sunrice\Actions\Assets\UploadAsset;
use Sunrice\Events\ContentChanged;
use Sunrice\Models\Form;
use Sunrice\Permissions\SyncPermissions;

/**
 * Creates or updates a form definition: title, handle, fields and
 * settings (notify_emails, success_message, redirect_url, captcha).
 */
class SaveForm
{
    /** Field types allowed on public forms (containers and references excluded). */
    public const ALLOWED_TYPES = ['text', 'textarea', 'number', 'toggle', 'select', 'date', 'file'];

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function handle(?Form $form, array $attributes): Form
    {
        // Accepted file types may come as "pdf, jpg" (older forms): store a list.
        foreach ($attributes['fields'] ?? [] as $i => $field) {
            if (is_array($field) && is_string($field['config']['mimes'] ?? null)) {
                $attributes['fields'][$i]['config']['mimes'] = array_values(array_filter(array_map('trim', explode(',', $field['config']['mimes']))));
            }
        }

        $validated = Validator::make($attributes, [
            'handle' => [
                $form === null ? 'required' : 'sometimes',
                'alpha_dash', 'max:100',
                Rule::unique('sunrice_forms', 'handle')->ignore($form?->id),
            ],
            'title' => ['required', 'string', 'max:255'],
            'fields' => ['required', 'array'],
            'fields.*.handle' => ['required', 'alpha_dash', 'max:100', 'distinct'],
            'fields.*.type' => ['required', Rule::in(static::ALLOWED_TYPES)],
            'fields.*.label' => ['nullable', 'string', 'max:255'],
            'fields.*.required' => ['boolean'],
            'fields.*.validation' => ['nullable', 'array'],
            'fields.*.config' => ['nullable', 'array'],
            // File fields: accepted extensions and size limit.
            'fields.*.config.mimes' => ['nullable', 'array'],
            'fields.*.config.mimes.*' => ['string', 'regex:/^\.?[A-Za-z0-9]{1,10}$/', Rule::notIn(UploadAsset::BLOCKED_EXTENSIONS)],
            'fields.*.config.max_kb' => ['nullable', 'integer', 'min:1', 'max:2097152'],
            'settings' => ['nullable', 'array'],
            'settings.notify_emails' => ['nullable', 'string', 'max:1000'],
            'settings.success_message' => ['nullable', 'string', 'max:1000'],
            'settings.redirect_url' => ['nullable', 'string', 'max:255'],
            'settings.captcha' => ['nullable', 'boolean'],
        ], [
            'fields.*.config.mimes.*.regex' => 'Use file extensions such as "pdf" or "jpg".',
            'fields.*.config.mimes.*.not_in' => '":input" files can\'t be accepted: they could run as code.',
            'fields.*.config.max_kb.max' => 'The maximum file size can be at most 2 GB.',
        ])->validate();

        // validated() keeps only the config keys that have rules of their
        // own (mimes, max_kb): keep the rest too (a select's options, ...).
        foreach ($validated['fields'] as $i => $field) {
            $config = $attributes['fields'][$i]['config'] ?? null;
            if (is_array($config)) {
                $validated['fields'][$i]['config'] = [...$config, ...(array) ($field['config'] ?? [])];
            }
        }

        $form ??= new Form;
        $form->fill([
            'handle' => $validated['handle'] ?? $form->handle,
            'title' => $validated['title'],
            'fields' => Arr::get($validated, 'fields', $form->fields ?? []),
            'settings' => Arr::get($validated, 'settings', $form->settings ?? []),
        ]);
        $form->save();

        app(SyncPermissions::class)->handle();
        ContentChanged::dispatch('form_saved');

        return $form->refresh();
    }
}
