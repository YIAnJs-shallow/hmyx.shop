// 站内「豆包」圆球客服（2026-12-18）：点圆球打开对话面板，输入后 POST doubao_chat.php 取回复
// 纯原生 JS，无依赖；所有文本用 textContent 渲染（模型输出不拼 HTML，防 XSS）
(function () {
    var wrap = document.getElementById('doubao-wrap');
    if (!wrap) return;
    var orb = document.getElementById('doubao-orb');
    var panel = document.getElementById('doubao-panel');
    var closeBtn = document.getElementById('doubao-close');
    var body = document.getElementById('doubao-body');
    var form = document.getElementById('doubao-form');
    var input = document.getElementById('doubao-input');
    var send = document.getElementById('doubao-send');
    var csrf = wrap.getAttribute('data-csrf') || '';
    var busy = false;

    function scrollBottom() { body.scrollTop = body.scrollHeight; }

    function addMsg(text, cls) {
        var div = document.createElement('div');
        div.className = 'dp-msg ' + cls;
        div.textContent = text;
        body.appendChild(div);
        scrollBottom();
        return div;
    }

    function addTyping() {
        var div = document.createElement('div');
        div.className = 'dp-msg dp-bot dp-typing';
        div.innerHTML = '<i></i><i></i><i></i>';
        body.appendChild(div);
        scrollBottom();
        return div;
    }

    function openPanel() {
        panel.hidden = false;
        orb.setAttribute('aria-expanded', 'true');
        setTimeout(function () { input.focus(); }, 30);
    }

    function closePanel() {
        panel.hidden = true;
        orb.setAttribute('aria-expanded', 'false');
    }

    orb.addEventListener('click', function () {
        if (panel.hidden) openPanel(); else closePanel();
    });
    closeBtn.addEventListener('click', closePanel);
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !panel.hidden) closePanel();
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = input.value.trim();
        if (!text || busy) return;
        busy = true;
        send.disabled = true;
        input.value = '';
        addMsg(text, 'dp-me');
        var typing = addTyping();

        var fd = new FormData();
        fd.append('message', text);
        fd.append('csrf_token', csrf);

        fetch('doubao_chat.php', {
            method: 'POST',
            headers: { 'X-Requested-With': 'fetch' },
            body: fd,
            credentials: 'same-origin'
        }).then(function (r) {
            return r.json().catch(function () {
                throw new Error('服务器返回异常（HTTP ' + r.status + '）');
            });
        }).then(function (res) {
            typing.remove();
            if (res && res.success && res.reply) {
                addMsg(res.reply, 'dp-bot');
            } else {
                addMsg((res && res.message) ? res.message : '豆包这会儿有点忙，稍后再问一次～', 'dp-err');
                if (res && res.csrf_expired) setTimeout(function () { location.reload(); }, 1200);
            }
        }).catch(function (err) {
            typing.remove();
            addMsg('网络不太顺：' + (err && err.message ? err.message : '请求失败'), 'dp-err');
        }).then(function () {
            busy = false;
            send.disabled = false;
            input.focus();
        });
    });
})();
