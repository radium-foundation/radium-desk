<ul class="wa-inbox-thread-list list-unstyled mb-0 email-inbox-thread-list-skeleton" aria-hidden="true">
    @for($i = 0; $i < 8; $i++)
        <li class="email-inbox-skeleton-row">
            <span class="email-inbox-skeleton-line email-inbox-skeleton-line--title"></span>
            <span class="email-inbox-skeleton-line email-inbox-skeleton-line--subtitle"></span>
            <span class="email-inbox-skeleton-line email-inbox-skeleton-line--preview"></span>
        </li>
    @endfor
</ul>