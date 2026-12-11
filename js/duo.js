document.addEventListener('DOMContentLoaded', function () {
    // Returning from Duo: submit the challenge so ownCloud verifies it
    var form = document.getElementById('duo-verify-form');
    if (form) {
        form.submit();
        return;
    }

    // Optional: skip the "Authenticate with Duo" click (admin setting)
    var link = document.getElementById('duo-auth-link');
    if (link && link.href && link.getAttribute('data-auto-redirect') === '1') {
        window.location.replace(link.href);
    }
});
