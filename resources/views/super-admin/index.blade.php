@extends('layouts.app')
@section('title', 'Super Admin')
@section('page-title', 'Super Admin')

@section('content')
<div class="max-w-5xl mx-auto space-y-8" x-data="superAdmin()">

    @if(session('success'))
    <div class="bg-green-50 border border-green-200 rounded-xl px-5 py-3 text-sm text-green-700">
        {{ session('success') }}
    </div>
    @endif

    {{-- ── Users ─────────────────────────────────────────────────────── --}}
    <div>
        <div class="flex items-center justify-between mb-3">
            <h2 class="text-base font-semibold text-gray-800">Users</h2>
            <button type="button" @click="addOpen = !addOpen"
                class="flex items-center gap-1.5 text-sm bg-brand-600 hover:bg-brand-700 text-white px-3 py-1.5 rounded-lg transition-colors font-medium">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
                </svg>
                Add User
            </button>
        </div>

        {{-- Add user form --}}
        <div x-show="addOpen" x-cloak class="bg-white rounded-xl border border-gray-200 overflow-hidden mb-4">
            <form method="POST" action="{{ route('super-admin.users.store') }}">
                @csrf
                <div class="px-6 py-5 grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1">Name</label>
                        <input type="text" name="name" required value="{{ old('name') }}"
                            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500 focus:border-transparent">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1">Email</label>
                        <input type="email" name="email" required value="{{ old('email') }}"
                            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500 focus:border-transparent">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1">Password</label>
                        <input type="password" name="password" required
                            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500 focus:border-transparent">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1">Confirm Password</label>
                        <input type="password" name="password_confirmation" required
                            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500 focus:border-transparent">
                    </div>
                    <div class="col-span-2">
                        <label class="flex items-center gap-2 cursor-pointer select-none">
                            <input type="checkbox" name="is_super_admin" value="1" class="rounded border-gray-300 text-brand-600 focus:ring-brand-500">
                            <span class="text-sm text-gray-700">Grant super admin access</span>
                        </label>
                    </div>
                </div>
                <div class="px-6 py-3 bg-gray-50 border-t border-gray-100 flex items-center justify-end gap-2">
                    <button type="button" @click="addOpen = false"
                        class="text-sm border border-gray-200 text-gray-500 px-4 py-2 rounded-lg hover:bg-white transition-colors">
                        Cancel
                    </button>
                    <button type="submit"
                        class="text-sm bg-brand-600 hover:bg-brand-700 text-white px-4 py-2 rounded-lg transition-colors font-medium">
                        Create User
                    </button>
                </div>
            </form>
        </div>

        {{-- Users, grouped by what they are.
             One list of eighty names tells you nothing about who is who; the
             question people actually arrive with is "which of them is the Watches
             brand manager", and a deactivated account has no business sitting
             among the working ones. --}}
        @foreach($userGroups as $groupLabel => $groupUsers)
        <div class="mb-4">
            <div class="flex items-center gap-2 px-1 mb-1.5">
                <h3 class="text-xs font-semibold text-gray-500 uppercase tracking-wide">{{ $groupLabel }}</h3>
                <span class="text-xs text-gray-400">{{ $groupUsers->count() }}</span>
            </div>

        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden
                    {{ $groupLabel === 'Deactivated' ? 'opacity-70' : '' }}">
            @foreach($groupUsers as $user)
            <div x-data="{ open: false }" class="border-b border-gray-100 last:border-0">

                {{-- User row --}}
                <div class="flex items-center gap-3 px-5 py-3">
                    <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-brand-700 text-xs font-semibold text-white ring-1 ring-inset ring-white/20">
                        {{ strtoupper(substr($user->name, 0, 2)) }}
                    </div>

                    <div class="flex-1 min-w-0">
                        <div class="flex items-center gap-2">
                            <span class="text-sm font-medium text-gray-900">{{ $user->name }}</span>
                            @if($user->id === auth()->id())
                                <span class="text-xs text-gray-400">(you)</span>
                            @endif
                            @if($user->is_super_admin)
                                <span class="inline-flex items-center gap-1 text-xs bg-purple-100 text-purple-700 px-2 py-0.5 rounded-full font-medium">
                                    <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20"><path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z"/></svg>
                                    Super Admin
                                </span>
                            @endif
                            @if(!$user->is_active)
                                <span class="text-xs bg-red-100 text-red-600 px-2 py-0.5 rounded-full font-medium">Inactive</span>
                            @endif
                        </div>
                        <p class="text-xs text-gray-400 mt-0.5">{{ $user->email }}</p>
                    </div>

                    {{-- Quick actions --}}
                    <div class="flex items-center gap-2 shrink-0">
                        @if(!$user->is_super_admin)
                        <button type="button" @click="open = !open"
                            :class="open ? 'bg-brand-600 text-white border-brand-600' : 'border-gray-200 text-gray-600 hover:bg-gray-50'"
                            class="text-xs border px-3 py-1.5 rounded-lg transition-colors font-medium flex items-center gap-1">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/>
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                            </svg>
                            Manage
                        </button>
                        @endif
                        @if($user->id !== auth()->id())
                        <form method="POST" action="{{ route('super-admin.users.toggle-admin', $user) }}">
                            @csrf
                            <button type="submit" class="text-xs border border-gray-200 text-gray-500 px-2.5 py-1.5 rounded-lg hover:bg-gray-50 transition-colors">
                                {{ $user->is_super_admin ? 'Revoke Admin' : 'Make Admin' }}
                            </button>
                        </form>
                        <form method="POST" action="{{ route('super-admin.users.toggle', $user) }}"
                              onsubmit="return confirm('{{ $user->is_active ? 'Deactivate' : 'Activate' }} {{ addslashes($user->name) }}?')">
                            @csrf
                            <button type="submit"
                                class="text-xs px-2.5 py-1.5 rounded-lg transition-colors border
                                       {{ $user->is_active ? 'border-red-200 text-red-500 hover:bg-red-50' : 'border-green-200 text-green-600 hover:bg-green-50' }}">
                                {{ $user->is_active ? 'Deactivate' : 'Activate' }}
                            </button>
                        </form>
                        @endif
                    </div>
                </div>

                {{-- Expandable: Permissions + Stores --}}
                @if(!$user->is_super_admin)
                <div x-show="open" x-cloak class="border-t border-gray-100 bg-gray-50 px-5 py-4 grid grid-cols-1 md:grid-cols-2 gap-6">

                    {{-- Feature Permissions --}}
                    <div>
                        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide mb-3">Feature Access</p>
                        {{-- Which settings matter depends on the role: a brand
                             manager has no categories to be assigned work in, and
                             an e-commerce owner is not the brand side. Showing both
                             sets to everyone invited people to fill in the wrong one. --}}
                        <form method="POST" action="{{ route('super-admin.users.permissions', $user) }}" class="space-y-2"
                              x-data="{ role: @js($user->pcr_role) }">
                            @csrf
                            @php
                                $features = [
                                    'bulk_upload' => 'Bulk Upload',
                                    'sku_checker' => 'SKU Checker',
                                    'image_audit' => 'Image Audit',
                                    'store_sync'  => 'Store Image Sync',
                                    'ai_content'       => 'AI Content',
                                    'metafield_update' => 'Metafield Update',
                                    'product_request'  => 'Product Creation',
                                    'delete_product_request' => 'Product Creation: delete requests permanently',
                                    'photo_editor'     => 'Photo Editor (Photoroom)',
                                    'photo_upload'     => 'Photoshoot Upload (photographer)',
                                    'orders_dashboard' => 'Management Dashboard (company revenue)',
                                    'barcode_images'   => 'Barcode Image Grabber',
                                    'seo_audit'        => 'SEO Audit',
                                    'product_performance' => 'Product Performance (sales by product)',
                                    'ai_seo'           => 'AI SEO Support',
                                ];
                            @endphp
                            @foreach($features as $key => $label)
                            <label class="flex items-center gap-2.5 cursor-pointer select-none group">
                                <input type="checkbox" name="perm_{{ $key }}" value="1"
                                    {{ $user->{"perm_{$key}"} ? 'checked' : '' }}
                                    class="w-4 h-4 rounded border-gray-300 text-brand-600 focus:ring-brand-500">
                                <span class="text-sm text-gray-700 group-hover:text-gray-900">{{ $label }}</span>
                            </label>
                            @endforeach

                            {{-- Decides which product-request stages notify this user. --}}
                            <div class="pt-3">
                                <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wide mb-1.5">Product Request Role</label>
                                <select name="pcr_role" x-model="role"
                                    class="w-full rounded-lg border border-gray-300 px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                                    <option value="">No workflow role</option>
                                    @foreach(\App\Models\User::PCR_ROLES as $roleKey => $roleLabel)
                                        <option value="{{ $roleKey }}" @selected($user->pcr_role === $roleKey)>{{ $roleLabel }}</option>
                                    @endforeach
                                </select>
                                <p class="text-xs text-gray-400 mt-1">Controls which workflow stages notify this user.</p>
                            </div>

                            {{-- One person handles a category end to end, so a request
                                 raised against it lands on them without anyone choosing. --}}
                            @php
                                $ownedOptions = [];

                                foreach (\App\Models\ProductRequest::CATEGORIES as $category) {
                                    $heldBy = $categoryOwners[$category] ?? null;

                                    $ownedOptions[$category] = [
                                        'note' => $heldBy && $heldBy->id !== $user->id ? $heldBy->name : null,
                                    ];
                                }
                            @endphp

                            {{-- x-if, not x-show: a hidden field still submits, and a
                                 brand manager quietly keeping the categories they had
                                 as an owner would keep being given owner work with
                                 nothing on screen to explain it. --}}
                            <template x-if="role !== 'brand_manager'">
                            @include('super-admin.partials.category-picker', [
                                'name'     => 'pcr_categories',
                                'label'    => 'Categories Handled',
                                'options'  => $ownedOptions,
                                'selected' => $user->pcr_categories ?? [],
                                'help'     => 'New requests in these categories are assigned to this user automatically — '
                                            . 'every role except the photoshoot. Choosing one here takes it off whoever holds it now.',
                            ])
                            </template>

                            {{-- Several people can hold one category. The first is given
                                 the Brand Manager task on its requests and the rest are
                                 copied, so both are printed — a setting whose effect is
                                 invisible gets mistrusted. --}}
                            @php
                                $brandOptions = [];

                                foreach (\App\Models\ProductRequest::CATEGORIES as $category) {
                                    $assignee = $brandManagerAssignees[$category] ?? null;
                                    $others   = ($categoryBrandManagers[$category] ?? collect())
                                        ->where('id', '!=', $user->id)
                                        ->where('id', '!=', $assignee?->id);

                                    $brandOptions[$category] = [
                                        'note'   => $assignee
                                            ? 'task: ' . ($assignee->id === $user->id ? 'this user' : $assignee->name)
                                            : null,
                                        'strong' => $assignee?->id === $user->id,
                                        'extra'  => $others->isNotEmpty() ? 'copied: ' . $others->pluck('name')->join(', ') : null,
                                    ];
                                }
                            @endphp

                            <template x-if="role === 'brand_manager'">
                            @include('super-admin.partials.category-picker', [
                                'name'     => 'pcr_brand_categories',
                                'label'    => 'Brand Manager / Brand Coordinator',
                                'options'  => $brandOptions,
                                'selected' => $user->pcr_brand_categories ?? [],
                                'help'     => 'Several people can be brand manager for one category. The first holds the '
                                            . 'Brand Manager task on its new requests — supplying the product information and '
                                            . 'approving the content. Anyone else is copied on everything with no task of '
                                            . 'their own. Where nobody is chosen, the task falls to whoever handles the category.',
                            ])
                            </template>

                            {{-- Leather Goods on Blue Salon and Leather Goods on
                                 Samsonite are two brand sides followed by two
                                 people. Named here, the website wins for that
                                 one pairing and the category list covers the
                                 rest — leaving the plain category set as well
                                 keeps the notifications coming from every website. --}}
                            <template x-if="role === 'brand_manager'">
                            @php
                                $brandStoreOptions = [];

                                foreach ($stores as $store) {
                                    foreach (\App\Models\ProductRequest::CATEGORIES as $category) {
                                        $key      = \App\Models\User::storeCategoryKey($store->id, $category);
                                        $assignee = $storeCategoryBrandManagers[$key] ?? null;

                                        $brandStoreOptions[$key] = [
                                            'label'  => "{$category} · {$store->name}",
                                            'note'   => $assignee
                                                ? 'task: ' . ($assignee->id === $user->id ? 'this user' : $assignee->name)
                                                : null,
                                            'strong' => $assignee?->id === $user->id,
                                        ];
                                    }
                                }
                            @endphp

                            @include('super-admin.partials.category-picker', [
                                'name'     => 'pcr_brand_store_categories',
                                'label'    => 'Brand manager for a category on one website only',
                                'noun'     => 'pairings',
                                'options'  => $brandStoreOptions,
                                'selected' => $user->pcr_brand_store_categories ?? [],
                                'help'     => 'For a category followed on one website but not the others — Leather Goods on '
                                            . 'Blue Salon without the Samsonite requests. Named here, this beats Brand '
                                            . 'Manager / Brand Coordinator for that website alone, and the category\'s '
                                            . 'people are not copied on it. Clear the plain category above, or its notifications '
                                            . 'keep arriving from every website.',
                            ])
                            </template>

                            {{-- Watches on Blue Salon and Watches on PG are two jobs
                                 done by two people, which a plain category list
                                 cannot say. Named here, the website wins for that
                                 one pairing and the category list covers the rest. --}}
                            <template x-if="role !== 'brand_manager'">
                            @php
                                $storeCategoryOptions = [];

                                foreach ($stores as $store) {
                                    foreach (\App\Models\ProductRequest::CATEGORIES as $category) {
                                        $key    = \App\Models\User::storeCategoryKey($store->id, $category);
                                        $heldBy = $storeCategoryOwners[$key] ?? null;

                                        $storeCategoryOptions[$key] = [
                                            'label' => "{$category} · {$store->name}",
                                            'note'  => $heldBy && $heldBy->id !== $user->id ? $heldBy->name : null,
                                        ];
                                    }
                                }
                            @endphp

                            @include('super-admin.partials.category-picker', [
                                'name'     => 'pcr_store_categories',
                                'label'    => 'Categories handled on one website only',
                                'noun'     => 'pairings',
                                'options'  => $storeCategoryOptions,
                                'selected' => $user->pcr_store_categories ?? [],
                                'help'     => 'For a category split across websites — Watches on Blue Salon to one person, '
                                            . 'Watches on PG to another. Named here, this beats Categories Handled for that '
                                            . 'website alone. Leave empty when the same person handles a category everywhere.',
                            ])
                            </template>

                            {{-- A category is usually the right unit, but not always:
                                 Cole Haan sits in Leather Goods and is somebody
                                 else's brand. Naming it here overrides the category
                                 for that brand alone. --}}
                            @if($knownBrands)
                                @php
                                    $ownedBrandOptions = [];

                                    foreach ($knownBrands as $brand) {
                                        $heldBy = $brandOwners[$brand] ?? null;

                                        $ownedBrandOptions[$brand] = [
                                            'note' => $heldBy && $heldBy->id !== $user->id ? $heldBy->name : null,
                                        ];
                                    }
                                @endphp

                                <template x-if="role !== 'brand_manager'">
                                @include('super-admin.partials.category-picker', [
                                    'name'     => 'pcr_owned_brands',
                                    'label'    => 'Handles these brands only',
                                    'noun'     => 'brands',
                                    'options'  => $ownedBrandOptions,
                                    'selected' => $user->pcr_owned_brands ?? [],
                                    'help'     => 'Overrides Categories Handled for these brands. Cole Haan can go to one '
                                                . 'person while the rest of Leather Goods stays with another. Leave empty '
                                                . 'unless a brand really is handled apart from its category.',
                                ])
                                </template>

                                @php
                                    $managedBrandOptions = [];

                                    foreach ($knownBrands as $brand) {
                                        $heldBy = $brandManagersByBrand[$brand] ?? null;

                                        $managedBrandOptions[$brand] = [
                                            'note'   => $heldBy
                                                ? 'task: ' . ($heldBy->id === $user->id ? 'this user' : $heldBy->name)
                                                : null,
                                            'strong' => $heldBy?->id === $user->id,
                                        ];
                                    }
                                @endphp

                                <template x-if="role === 'brand_manager'">
                                @include('super-admin.partials.category-picker', [
                                    'name'     => 'pcr_managed_brands',
                                    'label'    => 'Brand manager for these brands only',
                                    'noun'     => 'brands',
                                    'options'  => $managedBrandOptions,
                                    'selected' => $user->pcr_managed_brands ?? [],
                                    'help'     => 'Overrides Brand Manager / Brand Coordinator for these brands: a brand named '
                                                . 'here goes to this user instead of the category\'s people. Someone set up for '
                                                . 'the category on that website still gets it too, and holds the task.',
                                ])
                                </template>
                            @endif

                            {{-- For a shared inbox that watches the whole process
                                 without holding a role on any one request. --}}
                            <div class="pt-3">
                                <label class="flex items-start gap-2.5 cursor-pointer select-none group">
                                    <input type="checkbox" name="pcr_notify_all" value="1"
                                        {{ $user->pcr_notify_all ? 'checked' : '' }}
                                        class="mt-0.5 w-4 h-4 rounded border-gray-300 text-brand-600 focus:ring-brand-500">
                                    <span class="text-sm text-gray-700 group-hover:text-gray-900 leading-tight">
                                        Copy on every product request
                                        <span class="block text-xs text-gray-400">
                                            Assignments, status changes, comments, holds and the daily chase — for every
                                            request, not just this user's own.
                                        </span>
                                    </span>
                                </label>
                            </div>

                            <div class="pt-2">
                                <button type="submit"
                                    class="text-xs bg-brand-600 hover:bg-brand-700 text-white px-3 py-1.5 rounded-lg transition-colors font-medium">
                                    Save Permissions
                                </button>
                            </div>
                        </form>
                    </div>

                    {{-- Store Access --}}
                    <div>
                        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide mb-3">Store Access</p>
                        <form method="POST" action="{{ route('super-admin.users.stores', $user) }}" class="space-y-2">
                            @csrf
                            @php $userStoreIds = $user->stores->pluck('id')->toArray(); @endphp
                            @forelse($stores as $store)
                            <label class="flex items-center gap-2.5 cursor-pointer select-none group">
                                <input type="checkbox" name="store_ids[]" value="{{ $store->id }}"
                                    {{ in_array($store->id, $userStoreIds) ? 'checked' : '' }}
                                    class="w-4 h-4 rounded border-gray-300 text-brand-600 focus:ring-brand-500">
                                <span class="text-sm text-gray-700 group-hover:text-gray-900">{{ $store->name }}</span>
                                @if($store->id === $user->active_store_id)
                                    <span class="text-xs bg-green-100 text-green-600 px-1.5 py-0.5 rounded-full">Active</span>
                                @endif
                            </label>
                            @empty
                            <p class="text-sm text-gray-400">No stores added yet.</p>
                            @endforelse
                            @if($stores->isNotEmpty())
                            <div class="pt-2">
                                <button type="submit"
                                    class="text-xs bg-brand-600 hover:bg-brand-700 text-white px-3 py-1.5 rounded-lg transition-colors font-medium">
                                    Save Stores
                                </button>
                            </div>
                            @endif
                        </form>
                    </div>

                </div>
                @endif
            </div>
            @endforeach
        </div>
        </div>
        @endforeach
    </div>

</div>

<script>
function superAdmin() {
    return {
        addOpen: {{ $errors->any() ? 'true' : 'false' }},
    };
}
</script>
@endsection
