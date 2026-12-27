<div>
    {{-- Inline styles: this app has no Filament theme build, and its stock CSS lacks these utilities. --}}
    @if ($tracked || $isAdmin)
        <section
            aria-labelledby="stock-heading"
            class="rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10 p-6"
        >
            <div class="flex items-center justify-between gap-4">
                <h3 id="stock-heading" class="text-base font-semibold text-gray-950 dark:text-white">Stock</h3>

                @if ($isAdmin)
                    <x-filament::button
                        :color="$tracked ? 'gray' : 'primary'"
                        size="sm"
                        wire:click="setTracking({{ $tracked ? 'false' : 'true' }})"
                        :wire:confirm="$tracked ? 'Stop tracking stock for this product? Past entries are kept.' : null"
                    >
                        {{ $tracked ? 'Stop tracking' : 'Track stock' }}
                    </x-filament::button>
                @endif
            </div>

            @if ($sharedBarcodes > 1)
                <p class="text-sm text-gray-500 dark:text-gray-400" style="margin-top: 0.75rem">
                    {{ $sharedBarcodes }} barcodes share this product, so their stock is counted together.
                    The register doesn’t say which one was sold.
                </p>
            @endif

            @if ($tracked)
                @unless ($counted)
                    <p class="text-sm text-gray-500 dark:text-gray-400" style="margin-top: 0.75rem">
                        Not counted yet. Start with a count so the stock is right from now on.
                    </p>
                @endunless

                @if ($counted)
                    <div class="flex items-center justify-between gap-4" style="margin-top: 1rem" @if ($syncWaiting) wire:poll.15s.visible @endif>
                        <div>
                            @if ($onHand !== null)
                                <p class="text-sm text-gray-500 dark:text-gray-400">In stock</p>
                                <p class="text-gray-950 dark:text-white" style="font-size: 1.875rem; line-height: 2.25rem; font-weight: 600; font-variant-numeric: tabular-nums">{{ $onHand }}</p>
                            @endif
                            <p class="text-sm text-gray-500 dark:text-gray-400">
                                @if ($syncWaiting)
                                    Sync requested. Waiting for the dashboard.
                                @elseif ($level === null)
                                    Sales aren’t taken off yet. Waiting for the first sync.
                                @elseif ($onHand === null)
                                    The number updates at the next sync.
                                @else
                                    Sales taken off {{ $level->as_of->diffForHumans() }}.
                                @endif
                            </p>
                            @if ($level?->sales_missing)
                                <p class="text-sm text-danger-600 dark:text-danger-400">Some sales are missing, so this may be too high. Count it again to fix it.</p>
                            @endif
                        </div>

                        @if ($isAdmin)
                            <x-filament::button color="gray" style="min-height: 2.75rem; flex-shrink: 0; white-space: nowrap" wire:click="requestSync" :disabled="$syncWaiting">
                                Sync now
                            </x-filament::button>
                        @endif
                    </div>
                @endif

                <form wire:submit="save" class="space-y-4" style="margin-top: 1rem">
                    <fieldset>
                        <legend class="sr-only">What do you want to record?</legend>
                        <div class="grid gap-2" style="grid-template-columns: repeat(3, minmax(0, 1fr))">
                            @foreach (\App\Enums\StockEntryType::enterable() as $option)
                                <x-filament::button
                                    wire:key="type-{{ $option->value }}"
                                    wire:click="$set('type', '{{ $option->value }}')"
                                    :color="$selected === $option ? 'primary' : 'gray'"
                                    :outlined="false"
                                    aria-pressed="{{ $selected === $option ? 'true' : 'false' }}"
                                    size="lg"
                                    style="min-height: 2.75rem"
                                >
                                    {{ $option->label() }}
                                </x-filament::button>
                            @endforeach
                        </div>
                    </fieldset>

                    <div>
                        <label for="stock-quantity" class="block text-sm font-medium text-gray-700 dark:text-gray-200" style="margin-bottom: 0.375rem">
                            {{ $selected->question() }}
                        </label>
                        <x-filament::input.wrapper :valid="! $errors->has('quantity')">
                            <x-filament::input
                                id="stock-quantity"
                                type="text"
                                inputmode="numeric"
                                autocomplete="off"
                                wire:model="quantity"
                            />
                        </x-filament::input.wrapper>
                        @error('quantity')
                            <p class="mt-1 text-sm text-danger-600 dark:text-danger-400" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <x-filament::button type="submit" size="lg" class="w-full" style="min-height: 2.75rem" wire:loading.attr="disabled" wire:target="save">
                        {{ $selected->submitLabel() }}
                    </x-filament::button>
                </form>

                @if ($entries->isNotEmpty())
                    <div class="border-t border-gray-100 pt-4 dark:border-white/10" style="margin-top: 1.5rem">
                        <h4 class="text-sm font-medium text-gray-950 dark:text-white">Recent entries</h4>
                        <ul class="mt-2 divide-y divide-gray-100 dark:divide-white/10">
                            @foreach ($entries as $entry)
                                <li wire:key="entry-{{ $entry->id }}" class="flex items-center justify-between gap-4 py-2 text-sm">
                                    <span class="{{ $entry->undoneBy ? 'text-gray-500 dark:text-gray-400' : 'text-gray-950 dark:text-white' }}">
                                        <span class="font-medium" @style(['text-decoration: line-through' => $entry->undoneBy])>{{ $entry->type->describe($entry->quantity) }}</span>
                                        <span class="block text-gray-500 dark:text-gray-400">
                                            {{ $entry->user_name }}, {{ $entry->occurred_at->diffForHumans() }}@if ($entry->undoneBy). Undone by {{ $entry->undoneBy->user_name }}@endif
                                        </span>
                                    </span>

                                    @if ($this->canUndo($entry))
                                        <x-filament::button
                                            color="gray"
                                            style="min-height: 2.75rem"
                                            wire:click="undo({{ $entry->id }})"
                                            wire:confirm="Undo “{{ $entry->type->describe($entry->quantity) }}”?"
                                            aria-label="Undo {{ $entry->type->describe($entry->quantity) }}"
                                        >
                                            Undo
                                        </x-filament::button>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            @endif
        </section>
    @endif
</div>
