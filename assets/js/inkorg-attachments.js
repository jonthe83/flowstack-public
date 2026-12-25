function ixLoadAttachments(root) {
  if (!root || !window.fetch) { return; }
  var nodes = root.querySelectorAll('[data-ix-atts]');
  if (!nodes.length) { return; }
  var thread = nodes[0].getAttribute('data-ix-thread') || '';
  var url = new URL(window.location.href);
  url.searchParams.set('p', 'inkorg');
  url.searchParams.set('ix_part', 'attachments');
  if (thread) { url.searchParams.set('id', thread); }
  fetch(url.toString(), {credentials: 'same-origin', headers: {Accept: 'application/json'}})
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (!j || !j.rows) { return; }
      Array.prototype.forEach.call(nodes, function (node) {
        var id = node.getAttribute('data-ix-atts') || '';
        if (j.rows[id]) { node.outerHTML = j.rows[id]; }
      });
    })
    .catch(function () {});
}
ixLoadAttachments(document.getElementById('ix-conv'));
window.addEventListener('pageshow', function (ev) {
  if (ev.persisted) {
    ixCancelFlight();
    var box = document.getElementById('ix');
    if (box) { box.removeAttribute('aria-busy'); }
  }
  ixLoadAttachments(document.getElementById('ix-conv'));
});
