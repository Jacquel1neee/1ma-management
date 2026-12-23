@props([
    'label',
    'zh',
    'icon',
    'value' => '—',
])

<article class="dashboard-stat-card">

    <div class="stat-icon">
        <x-management.icon :name="$icon" />
    </div>

    <span class="stat-label"
          data-en="{{ $label }}"
          data-zh="{{ $zh }}">
        {{ $label }}
    </span>

    <strong class="stat-value">
        {{ $value }}
    </strong>

    <small class="stat-caption"
           data-en="Awaiting data"
           data-zh="等待数据">
        Awaiting data
    </small>

</article>
