const loginCooldown = document.getElementById('login-cooldown');
const cooldownDeadline = Date.now() + Number(loginCooldown.dataset.seconds) * 1000;

const cooldownInterval = window.setInterval(() => {
  const seconds = Math.max(0, Math.ceil((cooldownDeadline - Date.now()) / 1000));
  if (seconds === 0) {
    window.clearInterval(cooldownInterval);
    document.getElementById('cooldown-message').textContent = 'You can try signing in now.';
    return;
  }

  loginCooldown.textContent = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}, 250);
