<?php

namespace App\Http\Requests;

use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class StoreBuiltAgentRequest extends StoreAgentRequest
{
    protected function prepareForValidation(): void
    {
        $state = $this->session()->get('agent_builder');
        abort_unless(is_array($state) && $state['owner'] === $this->user()->id
            && $state['revision'] !== null && $state['revision'] === $this->input('revision'), 409, 'This draft has changed. Generate a new draft first.');

        $this->replace(array_diff_key($state['draft'], ['knowledge_ids' => true]) + ['is_shared' => false]);
        $uploads = $this->files->all();
        $files = $uploads['knowledge'] ?? [];
        $selected = array_intersect_key($state['sources'], array_flip($state['draft']['knowledge_ids']));

        if (array_diff_key($uploads, ['knowledge' => true]) !== [] || ! is_array($files)
            || array_diff_key($selected, $files) !== [] || array_diff_key($files, $selected) !== []) {
            throw ValidationException::withMessages(['knowledge' => 'The selected Knowledge files are missing or have changed.']);
        }

        foreach ($selected as $id => $source) {
            $file = $files[$id];
            if (! $file instanceof UploadedFile || ! $file->isValid()
                || $file->getClientOriginalName() !== $source['original_name']
                || hash_file('sha256', $file->getPathname()) !== $source['hash']) {
                throw ValidationException::withMessages(['knowledge' => 'A selected Knowledge file has changed.']);
            }
        }
    }
}
