<?php

use App\Models\ActivityLog;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

return new class extends Component
{
    use WithPagination;

    public $user;

    public bool $showHelpModal = false;

    public function mount(): void
    {
        $this->user = auth()->user()->load(['person', 'units']);
    }

    public function getUserActivitiesProperty()
    {
        return ActivityLog::where('user_id', auth()->id())
            ->latest()
            ->paginate(15, pageName: 'activities_page');
    }
}; ?>

<div dir="rtl">
    {{-- Header --}}
    <x-header title="پروفایل من" separator progress-indicator>
        <x-slot:actions>
            <x-help:button section="profile" wireModel="showHelpModal" />
            <x-theme-selector />
        </x-slot:actions>
    </x-header>

    <x-help:modal wireModel="showHelpModal" section="profile" />

    {{-- User Info Card --}}
    <x-card shadow class="mb-6">
        <div class="flex items-center gap-6">
            {{-- Avatar --}}
            <div class="avatar placeholder flex-shrink-0">
                <div class="bg-primary text-primary-content rounded-full w-20 h-20">
                    <span class="text-3xl font-bold">{{ mb_substr($user->name, 0, 1) }}</span>
                </div>
            </div>

            {{-- User Details --}}
            <div class="flex-1 min-w-0">
                <h2 class="text-xl font-bold">{{ $user->name }}</h2>
                <div class="flex flex-wrap gap-3 mt-2 text-sm text-base-content/60">
                    <span class="flex items-center gap-1">
                        <x-icon name="o-identification" class="w-4 h-4" />
                        کد ملی: {{ $user->n_code ?? '-' }}
                    </span>
                    <span class="flex items-center gap-1">
                        <x-icon name="o-building-office" class="w-4 h-4" />
                        {{ $user->person?->unit?->name ?? '-' }}
                    </span>
                    @if($user->units && $user->units->count())
                        <span class="flex items-center gap-1">
                            <x-icon name="o-user-group" class="w-4 h-4" />
                            {{ $user->units->pluck('name')->join('، ') }}
                        </span>
                    @endif
                </div>
            </div>

            {{-- Quick Actions --}}
            <div class="flex gap-2 flex-shrink-0">
                <x-button icon="o-key" label="تغییر رمز عبور" class="btn-outline btn-sm" link="/users/changepassword" />
            </div>
        </div>
    </x-card>

    {{-- Tabs Section --}}
    <div x-data="{ activeTab: 'activities' }">
        {{-- Tab Navigation --}}
        <div class="tabs tabs-boxed mb-4 bg-base-200 p-1 rounded-lg">
            <a class="tab flex-1 gap-2 transition-all"
               :class="{ 'tab-active bg-base-100 shadow-sm font-bold': activeTab === 'activities' }"
               @click="activeTab = 'activities'">
                <x-icon name="o-clock" class="w-4 h-4" />
                فعالیت‌ها
            </a>
        </div>

        {{-- Activities Tab --}}
        <div x-show="activeTab === 'activities'" x-transition>
            <x-card shadow>
                <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                    <x-icon name="o-clock" class="w-5 h-5 text-secondary" />
                    آخرین فعالیت‌ها
                </h3>

                @forelse($this->userActivities as $activity)
                    @php
                        $icon = match($activity->type) {
                            'created' => ['o-plus-circle', 'text-success'],
                            'updated' => ['o-pencil-square', 'text-info'],
                            'deleted' => ['o-trash', 'text-error'],
                            'login' => ['o-arrow-right-on-rectangle', 'text-primary'],
                            'logout' => ['o-arrow-left-on-rectangle', 'text-warning'],
                            default => ['o-document-text', 'text-base-content'],
                        };
                        $typeLabel = match($activity->type) {
                            'created' => 'ایجاد',
                            'updated' => 'ویرایش',
                            'deleted' => 'حذف',
                            'login' => 'ورود',
                            'logout' => 'خروج',
                            default => $activity->type,
                        };
                    @endphp
                    <div class="flex items-center gap-3 p-3 rounded-lg hover:bg-base-200 transition border-b border-base-200 last:border-0">
                        <x-icon name="{{ $icon[0] }}" class="w-5 h-5 {{ $icon[1] }} flex-shrink-0" />

                        <div class="flex-1 min-w-0">
                            <p class="text-sm truncate">{{ $activity->description }}</p>
                            <span class="text-[10px] text-base-content/40">{{ $typeLabel }}</span>
                        </div>

                        <span class="text-[10px] text-base-content/40 whitespace-nowrap">
                            {{ $activity->created_at?->diffForHumans() ?? '' }}
                        </span>
                    </div>
                @empty
                    <div class="text-center py-12 text-base-content/30">
                        <x-icon name="o-clock" class="w-12 h-12 mx-auto mb-3" />
                        <p class="text-sm">هنوز فعالیتی ثبت نشده</p>
                    </div>
                @endforelse

                @if($this->userActivities->hasPages())
                    <div class="mt-4 pt-4 border-t border-base-200">
                        {{ $this->userActivities->links() }}
                    </div>
                @endif
            </x-card>
        </div>
    </div>
</div>
