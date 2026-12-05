<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A new Kubernetes cluster (docs/KUBERNETES.md). */
final class ClusterRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** Lowercase letters, digits and dashes (it names the cluster's nodes). */
            'name' => ['required', 'string', 'min:2', 'max:40', 'regex:/^[a-z]([a-z0-9-]*[a-z0-9])?$/'],
            'region_id' => ['required', 'uuid'],
            'kubernetes_version_id' => ['required', 'uuid'],
            /** The plan every node runs on (control and workers): a fixed plan meeting the version's minimum. */
            'size_id' => ['required', 'uuid'],
            'workers' => ['required', 'integer', 'between:1,50'],
            /** 3 control nodes instead of 1 (chosen now; it can't change later). */
            'ha' => ['sometimes', 'boolean'],
            'autoscaling' => ['sometimes', 'boolean'],
            'min_workers' => ['nullable', 'required_if:autoscaling,true', 'integer', 'between:1,50'],
            'max_workers' => ['nullable', 'required_if:autoscaling,true', 'integer', 'between:1,50'],
            'ssh_key_id' => ['nullable', 'uuid'],
            'node_disk_gb' => ['nullable', 'integer', 'between:10,500'],
            'project_id' => ['nullable', 'uuid'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.regex' => 'Use lowercase letters, digits and dashes, starting with a letter.'];
    }
}
