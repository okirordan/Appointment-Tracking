<?php

namespace App\Http\Requests\EMemo;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoPriority;
use App\Enums\EMemo\MemoType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Draft fields (FR-1.1–1.6). Partial drafts are fine; completeness is checked on review or dispatch. */
class SaveDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // The controller authorises against MemoPolicy.
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $position = Rule::exists('positions', 'id')->where('active', true);

        return [
            'type' => ['required', Rule::enum(MemoType::class)],
            'custom_type' => ['nullable', 'string', 'max:60'],
            'category_id' => ['nullable', 'integer', Rule::exists('memo_categories', 'id')->where('active', true)],
            'letterhead_id' => ['nullable', 'integer', Rule::exists('memo_letterheads', 'id')->where('active', true)],
            'template_id' => ['nullable', 'integer', Rule::exists('memo_templates', 'id')->where('active', true)],
            'from_position_id' => ['nullable', 'integer', $position],
            'priority' => ['required', Rule::enum(MemoPriority::class)],
            'action_required' => ['required', Rule::enum(MemoAction::class)],
            'confidential' => ['boolean'],
            'allow_cc_comment' => ['boolean'],
            'require_acknowledgement' => ['boolean'],
            'requested_due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'subject_file_id' => ['nullable', 'integer', Rule::exists('subject_files', 'id')->where('status', 'open')->where('confidential', 0)],
            'subject' => ['nullable', 'string', 'max:250'],
            'body_html' => ['nullable', 'string', 'max:200000'],
            'to' => ['array', 'max:200'],
            'to.*' => ['integer', 'distinct', $position],
            'thru' => ['array', 'max:12'],
            'thru.*' => ['integer', 'distinct', $position],
            'cc' => ['array', 'max:200'],
            'cc.*' => ['integer', 'distinct', $position],
            'thru_skips' => ['array', 'max:12'],
            'thru_skips.*.position_id' => ['required', 'integer', $position],
            'thru_skips.*.reason' => ['nullable', 'string', 'max:1000'],
            'lock_version' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'subject.max' => 'Keep the subject to 250 characters or fewer.',
            'custom_type.max' => 'Keep the memo type to 60 characters or fewer.',
            '*.exists' => 'One of the chosen offices or options is no longer available.',
        ];
    }
}
