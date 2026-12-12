{{-- Weekly schedule grid: days[weekday][open|windows]. $hours = rows grouped by weekday. --}}
        @foreach(\App\Models\BarberHour::DAYS as $num => $name)
            @php
                $rows = $hours->get($num, collect())->values();
                $open = old("days.$num.open", $rows->isNotEmpty());
            @endphp
            <div class="rounded-xl p-3" style="background:rgba(255,255,255,.03);border:1px solid rgba(255,255,255,.06)" x-data="{ open: {{ $open ? 'true' : 'false' }}, split: {{ $rows->count() > 1 ? 'true' : 'false' }} }">
                <div class="flex flex-wrap items-center gap-3">
                    <label class="flex items-center gap-2 w-32 text-white font-medium">
                        <input type="checkbox" name="days[{{ $num }}][open]" value="1" x-model="open"> {{ $name }}
                    </label>
                    <template x-if="open">
                        <div class="flex flex-wrap items-center gap-2 text-sm">
                            <input type="time" name="days[{{ $num }}][windows][0][opens]" value="{{ old("days.$num.windows.0.opens", $rows->get(0)?->opens() ?? '10:00') }}" class="input-field py-1" style="width:8.25rem;min-width:8.25rem;padding-left:.6rem;padding-right:.4rem" aria-label="{{ $name }} abre">
                            <span class="text-white/40">a</span>
                            <input type="time" name="days[{{ $num }}][windows][0][closes]" value="{{ old("days.$num.windows.0.closes", $rows->get(0)?->closes() ?? '20:00') }}" class="input-field py-1" style="width:8.25rem;min-width:8.25rem;padding-left:.6rem;padding-right:.4rem" aria-label="{{ $name }} cierra">
                            <template x-if="split">
                                <span class="flex items-center gap-2">
                                    <span class="text-white/40">y</span>
                                    <input type="time" name="days[{{ $num }}][windows][1][opens]" value="{{ old("days.$num.windows.1.opens", $rows->get(1)?->opens() ?? '15:00') }}" class="input-field py-1" style="width:8.25rem;min-width:8.25rem;padding-left:.6rem;padding-right:.4rem" aria-label="{{ $name }} segundo turno abre">
                                    <span class="text-white/40">a</span>
                                    <input type="time" name="days[{{ $num }}][windows][1][closes]" value="{{ old("days.$num.windows.1.closes", $rows->get(1)?->closes() ?? '21:00') }}" class="input-field py-1" style="width:8.25rem;min-width:8.25rem;padding-left:.6rem;padding-right:.4rem" aria-label="{{ $name }} segundo turno cierra">
                                </span>
                            </template>
                            <button type="button" class="text-xs text-tribio-cyan underline" @click="split = !split" x-text="split ? 'Quitar 2.º turno' : '+ 2.º turno'"></button>
                        </div>
                    </template>
                    <span x-show="!open" class="text-white/40 text-sm">Cerrado</span>
                </div>
            </div>
        @endforeach
