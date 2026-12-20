@php
    $resolvedModule = isset($module)
        ? \App\Services\Documentation\PermissionsDocumentationData::normalizeModule($module)
        : \App\Services\Documentation\PermissionsDocumentationData::resolveModuleForGuide(
            $group ?? ($activeGroup ?? null),
            $sub ?? ($activeSub ?? null),
        );
    $permissionsHref = \App\Services\Documentation\PermissionsDocumentationData::guideUrl($resolvedModule, 'sec-permissions-matrix');
    $wireModuleArg = $resolvedModule !== null ? "'{$resolvedModule}'" : 'null';
@endphp

<div style="display: flex; justify-content: flex-end; margin: 0 0 12px 0;">
    <a
        href="{{ $permissionsHref }}"
        wire:click.prevent="openPermissionsGuide({!! $wireModuleArg !!}, 'sec-permissions-matrix')"
        class="perm-section-jump-link"
        style="display: inline-flex; align-items: center; gap: 7px; padding: 8px 14px; border-radius: 10px; border: 1px solid #bfdbfe; background: #eff6ff; color: #1d4ed8; font-size: 13px; font-weight: 800; text-decoration: none; transition: all 0.15s ease;"
    >
        <span aria-hidden="true">🛡️</span>
        <span>{{ __('documentation.common.permissions_link') }}</span>
    </a>
</div>
