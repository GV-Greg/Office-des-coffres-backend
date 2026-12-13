{{-- Référentiel admin des icônes d'items.
     Les icônes ne sont jamais hébergées sur ODC — seul l'ID Celsius est stocké, l'URL CDN est
     construite à la volée. Mention de propriété Celsius visible en bas de page. --}}
<x-app-layout>
    <x-slot name="header">
        {{ __('item_icons.title') }}
    </x-slot>

    <div class="pl-14 py-6">
        <div class="w-3/4 mx-auto px-4 sm:px-6 lg:px-8 space-y-6">

            {{-- Flash --}}
            @if(session('status'))
                <p role="status" class="text-sm text-green-700 dark:text-green-300">{{ session('status') }}</p>
            @endif
            @if($errors->any())
                <div role="alert" class="text-sm text-red-700 dark:text-red-300">
                    <ul class="list-disc pl-5">
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            {{-- Formulaire d'ajout --}}
            <section class="bg-white dark:bg-gray-700 overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6 text-gray-900 dark:text-gray-100">
                    <h2 class="font-bold mb-4">{{ __('item_icons.add_heading') }}</h2>

                    <form method="POST" action="{{ route('item-icons.store') }}" class="space-y-4">
                        @csrf

                        {{-- Deux lignes de trois cases : noms français et référence, puis noms anglais, aperçu et bouton --}}
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                            <div>
                                <label for="item_name" class="block text-sm font-medium mb-1">
                                    {{ __('item_icons.item_name') }} <span aria-hidden="true">*</span>
                                </label>
                                <input type="text"
                                       id="item_name" name="item_name"
                                       value="{{ old('item_name') }}"
                                       required maxlength="150"
                                       placeholder="{{ __('item_icons.item_name_help') }}"
                                       class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm shadow-sm focus:ring-blue-500 focus:border-blue-500">
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('item_icons.item_name_help') }}</p>
                            </div>

                            <div>
                                <label for="item_name_plural" class="block text-sm font-medium mb-1">
                                    {{ __('item_icons.item_name_plural') }}
                                </label>
                                <input type="text"
                                       id="item_name_plural" name="item_name_plural"
                                       value="{{ old('item_name_plural') }}"
                                       maxlength="150"
                                       class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm shadow-sm focus:ring-blue-500 focus:border-blue-500">
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('item_icons.item_name_plural_help') }}</p>
                            </div>

                            <div>
                                <label for="icon_ref" class="block text-sm font-medium mb-1">
                                    {{ __('item_icons.icon_ref') }} <span aria-hidden="true">*</span>
                                </label>
                                <input type="text"
                                       id="icon_ref" name="icon_ref"
                                       value="{{ old('icon_ref') }}"
                                       required maxlength="200"
                                       autocomplete="off"
                                       class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm shadow-sm focus:ring-blue-500 focus:border-blue-500"
                                       x-data
                                       x-on:input="$dispatch('preview-id', { id: $el.value })">
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('item_icons.icon_ref_help') }}</p>
                            </div>

                            {{-- Les deux noms anglais, facultatifs --}}
                            <div>
                                <label for="name_en" class="block text-sm font-medium mb-1">
                                    {{ __('item_icons.name_en') }}
                                </label>
                                <input type="text"
                                       id="name_en" name="name_en"
                                       value="{{ old('name_en') }}"
                                       maxlength="150" lang="en"
                                       class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm shadow-sm focus:ring-blue-500 focus:border-blue-500">
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('item_icons.name_en_help') }}</p>
                            </div>

                            <div>
                                <label for="name_en_plural" class="block text-sm font-medium mb-1">
                                    {{ __('item_icons.name_en_plural') }}
                                </label>
                                <input type="text"
                                       id="name_en_plural" name="name_en_plural"
                                       value="{{ old('name_en_plural') }}"
                                       maxlength="150" lang="en"
                                       class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm shadow-sm focus:ring-blue-500 focus:border-blue-500">
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('item_icons.name_en_plural_help') }}</p>
                            </div>

                            {{-- Troisième case de la ligne des noms anglais : aperçu live + bouton --}}
                            <div x-data="iconPreview()"
                                 x-on:preview-id.window="update($event.detail.id)"
                                 class="flex justify-center items-center">
                                {{-- Le groupe (libellé, cadre, bouton) est centré dans sa case ; le libellé reste calé sur le cadre --}}
                                <div>
                                <p class="text-xs font-medium mb-1">{{ __('item_icons.preview') }}</p>
                                {{-- Le libellé reste au-dessus : le bouton se centre sur le cadre de l'icône, pas sur le libellé --}}
                                <div class="flex items-center gap-4">
                                <template x-if="url">
                                    <img :src="url" :alt="@js(__('item_icons.preview_label'))"
                                         width="48" height="48"
                                         class="rounded border border-gray-200 dark:border-gray-600"
                                         x-on:error="broken = true; url = null">
                                </template>
                                <template x-if="!url && broken">
                                    <p class="text-xs text-red-600 dark:text-red-400">{{ __('item_icons.no_preview') }}</p>
                                </template>
                                <template x-if="!url && !broken">
                                    <div class="w-12 h-12 rounded border border-dashed border-gray-300 dark:border-gray-600"></div>
                                </template>
                                    <button type="submit"
                                            class="px-6 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-bold rounded">
                                        {{ __('item_icons.save') }}
                                    </button>
                                </div>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            </section>

            {{-- Recherche --}}
            <form method="GET" action="{{ route('item-icons.index') }}" class="flex gap-2">
                <input type="search" name="search" value="{{ $search }}"
                       placeholder="{{ __('item_icons.search') }}"
                       aria-label="{{ __('item_icons.search_label') }}"
                       class="rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 text-sm shadow-sm w-64 focus:ring-blue-500 focus:border-blue-500">
                <button type="submit"
                        class="px-3 py-2 bg-gray-600 hover:bg-gray-700 text-white text-sm font-bold rounded">
                    {{ __('item_icons.search_button') }}
                </button>
                @if($search)
                    <a href="{{ route('item-icons.index') }}"
                       class="px-3 py-2 bg-gray-200 dark:bg-gray-600 hover:bg-gray-300 dark:hover:bg-gray-500 text-gray-800 dark:text-gray-100 text-sm rounded">
                        {{ __('item_icons.search_reset') }}
                    </a>
                @endif
            </form>

            {{-- Liste --}}
            <section class="bg-white dark:bg-gray-700 overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6 text-gray-900 dark:text-gray-100">
                    <h2 class="font-bold mb-4">{{ __('item_icons.title') }}</h2>

                    @if($icons->isEmpty())
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('item_icons.empty') }}</p>
                    @else
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-gray-200 dark:border-gray-600 text-left">
                                    <th class="py-2 pr-4 w-10">{{ __('item_icons.col_icon') }}</th>
                                    <th class="py-2 pr-4">{{ __('item_icons.col_item') }}</th>
                                    <th class="py-2 pr-4">{{ __('item_icons.col_en') }}</th>
                                    <th class="py-2 pr-4">{{ __('item_icons.col_ref') }}</th>
                                    <th class="py-2 text-right">{{ __('item_icons.col_actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($icons as $icon)
                                    <tr class="border-b border-gray-100 dark:border-gray-600 align-middle"
                                        x-data="{ editing: false }">
                                        {{-- Icône CDN --}}
                                        <td class="py-2 pr-4">
                                            <img src="{{ $icon->iconUrl() }}"
                                                 alt="{{ $icon->item_name }}"
                                                 width="32" height="32"
                                                 loading="lazy"
                                                 class="rounded"
                                                 onerror="this.style.display='none'">
                                        </td>

                                        {{-- Trois cellules pour les cinq champs modifiables : noms français (singulier, puis pluriel
                                             dessous), noms anglais (idem), référence. Chaque champ montre son texte, ou son champ de
                                             saisie pendant la modification, rattaché par `form` au formulaire de la ligne (cellule des actions). --}}
                                        @foreach([
                                            [['item_name', true, 150, null, 'font-medium'], ['item_name_plural', false, 150, null, 'text-xs text-gray-500 dark:text-gray-400']],
                                            [['name_en', false, 150, 'en', 'font-medium'], ['name_en_plural', false, 150, 'en', 'text-xs text-gray-500 dark:text-gray-400']],
                                            [['icon_ref', true, 200, null, 'font-mono']],
                                        ] as $cell)
                                            <td class="py-2 pr-4">
                                                @foreach($cell as [$field, $required, $max, $lang, $style])
                                                    <span x-show="!editing" class="block {{ $style }}" @if($lang) lang="{{ $lang }}" @endif>{{ $icon->getAttribute($field) }}</span>
                                                    <input x-show="editing"
                                                           type="text" name="{{ $field }}"
                                                           form="edit-{{ $icon->id }}"
                                                           value="{{ $icon->getAttribute($field) }}"
                                                           maxlength="{{ $max }}" @if($required) required @endif
                                                           @if($lang) lang="{{ $lang }}" @endif
                                                           autocomplete="off"
                                                           placeholder="{{ __('item_icons.'.$field) }}"
                                                           aria-label="{{ __('item_icons.'.$field) }}"
                                                           class="w-full mb-1 rounded border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-xs shadow-sm">
                                                @endforeach
                                            </td>
                                        @endforeach

                                        {{-- Actions --}}
                                        <td class="py-2 text-right">
                                            <div class="flex justify-end gap-1">
                                                <form id="edit-{{ $icon->id }}"
                                                      x-show="editing"
                                                      method="POST"
                                                      action="{{ route('item-icons.update', $icon) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <button type="submit"
                                                            class="px-2 py-1 bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold rounded">
                                                        {{ __('item_icons.update') }}
                                                    </button>
                                                </form>
                                                <button type="button"
                                                        x-show="!editing"
                                                        @click="editing = true"
                                                        class="px-2 py-1 bg-gray-500 hover:bg-gray-600 text-white text-xs font-bold rounded">
                                                    {{ __('item_icons.edit_heading') }}
                                                </button>
                                                <button type="button"
                                                        x-show="editing"
                                                        @click="editing = false"
                                                        class="px-2 py-1 bg-gray-400 hover:bg-gray-500 text-white text-xs font-bold rounded">
                                                    {{ __('item_icons.cancel') }}
                                                </button>

                                                <form method="POST"
                                                      action="{{ route('item-icons.destroy', $icon) }}"
                                                      onsubmit="return confirm(@js(__('item_icons.confirm_delete')))">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit"
                                                            class="px-2 py-1 bg-red-700 hover:bg-red-800 text-white text-xs font-bold rounded">
                                                        {{ __('item_icons.delete') }}
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>

                        <div class="mt-4">
                            {{ $icons->links() }}
                        </div>
                    @endif
                </div>
            </section>

            {{-- Copyright Celsius --}}
            <p class="text-xs text-gray-500 dark:text-gray-400 italic">
                <i class="fa-solid fa-circle-info mr-1"></i>{{ __('item_icons.copyright') }}
            </p>

        </div>
    </div>
</x-app-layout>

<script>
// Un seul endroit où vivent le motif d'URL du CDN et la forme d'une référence : ItemIcon::CDN_URL_PATTERN (« %s » = la
// référence) et ItemIcon::ICON_REF_REGEX. L'aperçu rejoue ItemIcon::parseIconRef() : adresse complète ou référence seule.
const ITEM_ICON_URL_PATTERN = @js(\App\Models\ItemIcon::CDN_URL_PATTERN);
const ITEM_ICON_REF = new RegExp('^' + @js(\App\Models\ItemIcon::ICON_REF_REGEX) + '$');
const ITEM_ICON_REF_MAX = @js(\App\Models\ItemIcon::ICON_REF_MAX);

function iconPreview() {
    return {
        url: null,
        broken: false,
        update(value) {
            this.broken = false;
            const [prefix, suffix] = ITEM_ICON_URL_PATTERN.split('%s');
            let ref = String(value).trim();
            if (ref.startsWith(prefix) && ref.endsWith(suffix)) {
                ref = ref.slice(prefix.length, ref.length - suffix.length);
            }
            this.url = ref.length <= ITEM_ICON_REF_MAX && ITEM_ICON_REF.test(ref)
                ? ITEM_ICON_URL_PATTERN.replace('%s', ref)
                : null;
        }
    };
}
</script>
