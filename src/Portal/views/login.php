<?php
/**
 * @var string|null $error
 * @var string $email
 */

use AEDFinder\Portal\View;

$error ??= null;
$email ??= '';
$hasError = $error !== null && $error !== '';
?>
<h1>Sign in</h1>
<p class="auth__sub">Hospital staff and administrators</p>

<?php if ($hasError): ?>
    <div class="flash flash--error" role="alert" id="login-error">
        <?= View::e($error) ?>
    </div>
<?php endif; ?>

<form method="post" action="<?= View::e(View::url('/portal/login')) ?>">
    <?= View::csrfField() ?>

    <div class="field">
        <label for="email">Email address</label>
        <input type="email" id="email" name="email" value="<?= View::e($email) ?>"
               autocomplete="username" spellcheck="false" autocapitalize="none"
               autocorrect="off" aria-describedby="<?= $hasError ? 'login-error' : '' ?>"
               required <?= $hasError ? 'autofocus' : '' ?>>
    </div>

    <div class="field">
        <label for="password">Password</label>
        <input type="password" id="password" name="password"
               autocomplete="current-password" required>
    </div>

    <button type="submit" class="btn btn--primary btn--block">Sign in</button>
</form>

<p class="auth__note">
    This portal is for hospital staff responding to alerts.<br>
    If someone is in danger now, call <strong>999</strong> first.
</p>
