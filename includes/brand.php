<?php
/**
 * Renderiza el logotipo SVG de TicketGlobal para la barra superior.
 */
function renderBrandBadge(): string {
    return '<span class="brand-badge" aria-hidden="true">'
        . '<svg viewBox="0 0 40 40" width="38" height="38" fill="none" xmlns="http://www.w3.org/2000/svg">'
        . '<defs>'
        . '<linearGradient id="tgGrad" x1="0" y1="0" x2="40" y2="40" gradientUnits="userSpaceOnUse">'
        . '<stop offset="0%" stop-color="#38bdf8"/>'
        . '<stop offset="55%" stop-color="#026cdf"/>'
        . '<stop offset="100%" stop-color="#6366f1"/>'
        . '</linearGradient>'
        . '</defs>'
        . '<rect x="1.5" y="1.5" width="37" height="37" rx="10" fill="url(#tgGrad)" stroke="rgba(255,255,255,0.45)" stroke-width="1.5"/>'
        . '<path d="M9 14.5C9 13.4 9.9 12.5 11 12.5H29C30.1 12.5 31 13.4 31 14.5V17.6C29.6 17.9 28.6 19.1 28.6 20.5C28.6 21.9 29.6 23.1 31 23.4V25.5C31 26.6 30.1 27.5 29 27.5H11C9.9 27.5 9 26.6 9 25.5V23.4C10.4 23.1 11.4 21.9 11.4 20.5C11.4 19.1 10.4 17.9 9 17.6V14.5Z" fill="#ffffff" fill-opacity="0.95"/>'
        . '<circle cx="20" cy="20" r="4.3" stroke="#026cdf" stroke-width="1.7"/>'
        . '<ellipse cx="20" cy="20" rx="2.1" ry="4.3" stroke="#026cdf" stroke-width="1.3"/>'
        . '<line x1="15.8" y1="20" x2="24.2" y2="20" stroke="#026cdf" stroke-width="1.3"/>'
        . '<circle cx="30" cy="10" r="2.2" fill="#fde047"/>'
        . '</svg>'
        . '</span>';
}
