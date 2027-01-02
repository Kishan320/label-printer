<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class MergeLabelBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'file_ids' => ['required', 'array', 'min:1'],
            'file_ids.*' => ['required', 'uuid', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file_ids.required' => 'At least one valid PDF file is required to generate the merged PDF.',
            'file_ids.min' => 'At least one valid PDF file is required to generate the merged PDF.',
            'file_ids.*.uuid' => 'An invalid file reference was provided.',
            'file_ids.*.distinct' => 'Duplicate file references are not allowed.',
        ];
    }
}
