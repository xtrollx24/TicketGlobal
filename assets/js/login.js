document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-demo-user]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const id = Number(btn.dataset.demoUser);
            const res = await apiCall('login_demo', { id_usuario: id });
            if (res.ok) {
                window.location.reload();
            } else {
                alert(res.error || 'Error al iniciar sesión');
            }
        });
    });

    const registerForm = document.getElementById('registerForm');
    if (registerForm) {
        registerForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const fd = new FormData(e.target);
            const payload = Object.fromEntries(fd.entries());
            const fb = document.getElementById('registerFeedback');
            fb.className = 'feedback';
            fb.textContent = 'Creando tu cuenta...';
            const res = await apiCall('register_buyer', payload);
            if (res.ok) {
                window.location.href = 'comprador.php';
            } else {
                fb.className = 'feedback error';
                fb.textContent = res.error;
            }
        });
    }
});
