{{-- web push: register /sw.js and save this browser's subscription for the signed-in staff member (new-order alerts, My profile → Notifications) --}}
@if (config('webpush.vapid.public_key'))
<script>
(function () {
    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) return;
    var key = @js(config('webpush.vapid.public_key'));
    function toBytes(s) { var p = '='.repeat((4 - s.length % 4) % 4), raw = atob((s + p).replace(/-/g, '+').replace(/_/g, '/')), out = new Uint8Array(raw.length); for (var i = 0; i < raw.length; ++i) out[i] = raw.charCodeAt(i); return out; }
    function b64(sub, name) { var k = sub.getKey(name); return k ? btoa(String.fromCharCode.apply(null, new Uint8Array(k))) : null; }
    navigator.serviceWorker.register('/sw.js').then(function (reg) {
        return Notification.requestPermission().then(function (perm) {
            if (perm !== 'granted') return null;
            return reg.pushManager.getSubscription().then(function (s) { return s || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: toBytes(key) }); });
        });
    }).then(function (sub) {
        if (!sub) return;
        fetch(@js(route('ops.push.subscribe')), { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
            body: JSON.stringify({ endpoint: sub.endpoint, keys: { p256dh: b64(sub, 'p256dh'), auth: b64(sub, 'auth') }, contentEncoding: (PushManager.supportedContentEncodings || ['aesgcm'])[0] }) });
    }).catch(function (e) { console.warn('Push subscription setup failed:', e); });
})();
</script>
@endif
