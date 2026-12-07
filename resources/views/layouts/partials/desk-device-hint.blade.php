<script>
    (function () {
        try {
            var coarse = window.matchMedia('(pointer: coarse)').matches === true;
            var shortSide = Math.min(window.screen.width, window.screen.height);
            var hint = coarse && shortSide < 1024 ? 'mobile' : 'desktop';
            document.cookie = 'desk_device_hint=' + hint + ';path=/;max-age=604800;samesite=lax';
        } catch (error) {
            // A failed probe stays desktop. Never mark a laptop as mobile.
        }
    })();
</script>
