@include('dashboard.partials.service-cases-empty-state', [
    'variant' => 'filtered',
    'colspan' => 8 + (($canManageTransactions ?? false) ? 1 : 0),
    'showSearchAgain' => true,
])