<?php

use App\Classes\Hook;
use App\Classes\Output;
use App\Events\AfterDashboardTitleEvent;
use App\Events\BeforeDashboardTitleEvent;

?>
<?php echo Output::dispatch( BeforeDashboardTitleEvent::class ); ?>

<div class="page-inner-header mb-4 flex items-start justify-between gap-4">
    {{-- The dashboard is compiled as a Vue template; never compile stored title/description text. --}}
    <div class="min-w-0" v-pre>
        <h3 class="text-2xl text-fontcolor font-bold">{{ $title ?? __( 'Unnamed Page' ) }}</h3>
        <p class="text-fontcolor-soft">{{ $description ?? __( 'No description' ) }}</p>
    </div>
    @if ( ! empty( $dashboardTitleActionTarget ) )
        <div id="{{ $dashboardTitleActionTarget }}" class="shrink-0"></div>
    @endif
</div>
@include( 'components.session-message' )

<?php echo Output::dispatch( AfterDashboardTitleEvent::class ); ?>
