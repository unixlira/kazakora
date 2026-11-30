// Funções da caixa de conversas do WhatsApp usadas na tela do computador
// (Inbox.vue) e no app de celular (App.vue, 29/11/2026). Sem estado: só
// formatação e a chamada ao servidor.

const AVATAR_COLORS = ['#25d366', '#53bdeb', '#ff8a65', '#a78bfa', '#f472b6', '#fbbf24', '#34d399', '#60a5fa'];

export function formatSize(bytes) {
    if (bytes < 1024 * 1024) return `${Math.max(1, Math.round(bytes / 1024))} KB`;
    return `${(bytes / 1024 / 1024).toFixed(1).replace('.', ',')} MB`;
}

export function attachmentIcon(file) {
    const type = file?.type || '';
    if (type.startsWith('image/')) return 'fa-image';
    if (type.startsWith('video/')) return 'fa-film';
    if (type.startsWith('audio/')) return 'fa-headphones';
    if (type === 'application/pdf') return 'fa-file-pdf';
    return 'fa-file-lines';
}

export function formatDuration(seconds) {
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

export async function request(url, { method = 'GET', body, headers = {} } = {}) {
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            // FormData (arquivo): o navegador põe o Content-Type com o boundary.
            ...(body && !(body instanceof FormData) ? { 'Content-Type': 'application/json' } : {}),
            ...(method !== 'GET' ? { 'X-XSRF-TOKEN': cookie('XSRF-TOKEN') } : {}),
            ...headers,
        },
        body: body instanceof FormData ? body : body ? JSON.stringify(body) : undefined,
    });

    // Sessão caiu: o servidor manda para a tela de login em vez do JSON.
    if (response.redirected && new URL(response.url).pathname.startsWith('/entrar')) {
        const error = new Error('Sessão expirada. Entre de novo.');
        error.sessao = true;
        throw error;
    }

    if (!response.ok) {
        let message = `Erro ${response.status}`;
        try {
            const data = await response.json();
            message = data.message || message;
        } catch {
            // resposta sem JSON
        }
        if (response.status === 419) message = 'Sessão expirada. Recarregue a página.';
        if (response.status === 413) message = 'Arquivo grande demais para o servidor.';
        const error = new Error(message);
        error.status = response.status;
        error.sessao = response.status === 401 || response.status === 419;
        throw error;
    }

    return response.json();
}

export function cookie(name) {
    const match = document.cookie.match(new RegExp(`(?:^|; )${name}=([^;]*)`));
    return match ? decodeURIComponent(match[1]) : '';
}

export function avatarColor(conversation) {
    return AVATAR_COLORS[(conversation?.id ?? 0) % AVATAR_COLORS.length];
}

export function initials(conversation) {
    const name = (conversation?.name ?? '').trim();
    if (!name) return null;
    const parts = name.split(/\s+/);
    return ((parts[0]?.[0] ?? '') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
}

export function displayName(conversation) {
    return conversation?.name || formatPhone(conversation?.phone);
}

export function formatPhone(phone) {
    const digits = String(phone ?? '').replace(/\D/g, '');
    const match = digits.match(/^55(\d{2})(\d{4,5})(\d{4})$/);
    return match ? `+55 ${match[1]} ${match[2]}-${match[3]}` : (digits ? `+${digits}` : 'Sem número');
}

export function listTime(iso) {
    if (!iso) return '';
    const date = new Date(iso);
    const today = new Date();
    const yesterday = new Date();
    yesterday.setDate(today.getDate() - 1);

    if (date.toDateString() === today.toDateString()) return hourMinute(iso);
    if (date.toDateString() === yesterday.toDateString()) return 'Ontem';
    if (today - date < 6 * 86400000) return date.toLocaleDateString('pt-BR', { weekday: 'long' });
    return date.toLocaleDateString('pt-BR');
}

export function dayLabel(iso) {
    const label = listTime(iso);
    if (/^\d{2}:\d{2}$/.test(label)) return 'Hoje';
    return label.charAt(0).toUpperCase() + label.slice(1);
}

export function hourMinute(iso) {
    return iso ? new Date(iso).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' }) : '';
}

export function tickTitle(message) {
    return {
        read: 'Lida',
        played: 'Ouvida',
        delivered: 'Entregue',
        sent: 'Enviada',
        failed: message.error || 'Falhou',
        draft_no_token: 'Não enviada: falta o token da Meta',
    }[message.status] ?? 'Enviando';
}

export function mediaUrl(message) {
    return `/admin/whatsapp/conversas/midia/${message.id}`;
}

export function linkify(text) {
    const escaped = String(text ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
    return escaped
        .replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener noreferrer" class="wa-link">$1</a>')
        .replace(/\*([^*\n]+)\*/g, '<strong>$1</strong>')
        .replace(/_([^_\n]+)_/g, '<em>$1</em>')
        .replace(/~([^~\n]+)~/g, '<s>$1</s>');
}
