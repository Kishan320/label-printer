<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class UploadLabelChunkRequest extends FormRequest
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
        $maxChunks = (int) config('label_cropper.max_chunks_per_file');
        $maxFileSizeKb = (int) ceil(((int) config('label_cropper.max_file_size_bytes')) / 1024);

        return [
            'file' => ['required', 'file', 'max:'.$maxFileSizeKb],
            'original_name' => ['required', 'string', 'max:255', 'regex:/\.pdf$/i'],
            'position' => ['required', 'integer', 'min:0'],
            'upload_id' => ['nullable', 'uuid'],
            'chunk_index' => ['required', 'integer', 'min:0', 'max:'.($maxChunks - 1)],
            'total_chunks' => ['required', 'integer', 'min:1', 'max:'.$maxChunks],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'original_name.regex' => 'Only PDF files (.pdf) are allowed.',
            'file.required' => 'Please select a PDF file to upload.',
            'file.file' => 'The uploaded item must be a valid file.',
        ];
    }
}
