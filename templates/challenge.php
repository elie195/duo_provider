<?php if (!empty($_['duo_error'])): ?>
<div class="duo-error">
    <p class="info"><?php p($l->t('Duo authentication is currently unavailable.')); ?></p>
    <p class="info"><small><?php p($l->t('Please try again later. If this keeps happening, contact your administrator.')); ?></small></p>
</div>
<?php elseif ($_['duo_code_pending']): ?>
<form method="POST" id="duo-verify-form">
    <input type="hidden" name="challenge" value="duo_redirect_complete" />
</form>
<p class="info"><?php p($l->t('Completing Duo authentication…')); ?></p>
<?php else: ?>
<p class="info"><?php p($l->t('You will be redirected to Duo Security to complete authentication.')); ?></p>
<p class="btn">
    <a href="<?php p($_['duo_auth_url']); ?>" id="duo-auth-link" class="button primary" data-auto-redirect="<?php p(!empty($_['duo_auto_redirect']) ? '1' : '0'); ?>">
        <?php p($l->t('Authenticate with Duo')); ?>
    </a>
</p>
<?php endif; ?>