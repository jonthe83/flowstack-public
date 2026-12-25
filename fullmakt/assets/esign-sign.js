(function () {
  var host = document.querySelector('.esign-doc-pages');
  if (!host) {
    return;
  }
  var url = host.getAttribute('data-pdf') || '';
  if (url === '') {
    return;
  }

  function hideFrame() {
    var frame = document.querySelector('.preview-pdf');
    if (frame) {
      frame.hidden = true;
    }
  }

  function paint(pdfjs) {
    if (!pdfjs || typeof pdfjs.getDocument !== 'function') {
      return;
    }
    if (window.FLOW_ESIGN_WORKER) {
      pdfjs.GlobalWorkerOptions.workerSrc = window.FLOW_ESIGN_WORKER;
    }
    pdfjs.getDocument(url).promise.then(function (pdf) {
      var chain = Promise.resolve();
      var pageNo;
      for (pageNo = 1; pageNo <= pdf.numPages; pageNo += 1) {
        chain = chain.then(function (n) {
          return function () {
            return pdf.getPage(n).then(function (page) {
              var wrap = document.createElement('div');
              wrap.className = 'esign-sheet';
              var canvas = document.createElement('canvas');
              canvas.setAttribute('role', 'img');
              canvas.setAttribute('aria-label', 'Sida ' + n);
              wrap.appendChild(canvas);
              host.appendChild(wrap);
              var width = host.clientWidth || 360;
              var base = page.getViewport({ scale: 1 });
              var scale = base.width > 0 ? width / base.width : 1;
              var viewport = page.getViewport({ scale: scale });
              var ctx = canvas.getContext('2d');
              canvas.width = Math.floor(viewport.width);
              canvas.height = Math.floor(viewport.height);
              return page.render({ canvasContext: ctx, viewport: viewport }).promise;
            });
          };
        }(pageNo));
      }
      return chain.then(hideFrame);
    }).catch(function () {
      /* Iframe-forhandsvisningen star kvar. */
    });
  }

  if (window.pdfjsLib) {
    paint(window.pdfjsLib);
    return;
  }
  var src = window.FLOW_ESIGN_PDFJS || '';
  if (src === '') {
    return;
  }
  var script = document.createElement('script');
  script.src = src;
  script.onload = function () {
    paint(window.pdfjsLib);
  };
  document.head.appendChild(script);
}());
