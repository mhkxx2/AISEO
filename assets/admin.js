/* AI SEO AutoFix Admin Scripts */
(function () {
  var toastContainer = null;

  function ensureToastContainer() {
    if (toastContainer) {
      return toastContainer;
    }
    toastContainer = document.createElement('div');
    toastContainer.className = 'aiseo-toast-container';
    document.body.appendChild(toastContainer);
    return toastContainer;
  }

  function showToast(message, type) {
    if (!message) {
      return;
    }
    var container = ensureToastContainer();
    var toast = document.createElement('div');
    toast.className = 'aiseo-toast aiseo-toast--' + (type || 'success');
    toast.textContent = message;
    container.appendChild(toast);
    setTimeout(function () {
      toast.classList.add('is-visible');
    }, 10);
    setTimeout(function () {
      toast.classList.remove('is-visible');
      setTimeout(function () {
        if (toast.parentNode) {
          toast.parentNode.removeChild(toast);
        }
      }, 300);
    }, 3000);
  }

  function parseJsonSafe(response) {
    return response.text().then(function (text) {
      if (!text) {
        return { success: false, data: { message: 'AI Service Busy. Please try again.' } };
      }
      try {
        return JSON.parse(text);
      } catch (e) {
        return { success: false, data: { message: 'AI Service Busy. Please try again.' } };
      }
    });
  }

  function clamp(value, min, max) {
    if (value < min) {
      return min;
    }
    if (value > max) {
      return max;
    }
    return value;
  }

  function initProgressBars() {
    var fills = document.querySelectorAll('.aiseo-progress-fill');
    if (!fills.length) {
      return;
    }
    fills.forEach(function (fill) {
      var raw = fill.getAttribute('data-progress');
      var pct = parseInt(raw, 10);
      if (isNaN(pct)) {
        pct = 0;
      }
      pct = clamp(pct, 0, 100);
      fill.style.width = pct + '%';
    });
  }

  function updateBulkProgress(fill, textEl, pct) {
    if (!fill) {
      return;
    }
    var clamped = clamp(pct, 0, 100);
    fill.style.width = clamped + '%';
    if (textEl) {
      textEl.textContent = clamped + '%';
    }
  }

  function initBulkFix() {
    var btn = document.querySelector('.aiseo-bulk-fix-btn');
    if (!btn) {
      return;
    }
    var progress = document.querySelector('.aiseo-bulk-progress');
    var fill = progress ? progress.querySelector('.aiseo-progress-fill') : null;
    var textEl = progress ? progress.querySelector('.aiseo-bulk-progress-text') : null;
    var notice = document.querySelector('.aiseo-bulk-notice');

    btn.addEventListener('click', function (event) {
      event.preventDefault();
      var count = parseInt(btn.getAttribute('data-count') || '0', 10);
      if (!count) {
        return;
      }
      if (!btn.dataset.originalLabel) {
        btn.dataset.originalLabel = btn.textContent;
      }
      btn.disabled = true;
      btn.classList.add('is-loading');
      btn.textContent = 'Processing...';
      if (progress) {
        progress.style.display = 'block';
      }
      updateBulkProgress(fill, textEl, 20);

      var form = new FormData();
      form.append('action', 'aiseo_bulk_fix_safe_issues');
      form.append('nonce', btn.getAttribute('data-nonce') || '');

      fetch(window.ajaxurl, {
        method: 'POST',
        credentials: 'same-origin',
        body: form
      })
        .then(parseJsonSafe)
        .then(function (data) {
          updateBulkProgress(fill, textEl, 100);
          btn.disabled = false;
          btn.classList.remove('is-loading');
          if (btn.dataset.originalLabel) {
            btn.textContent = btn.dataset.originalLabel;
          }

          if (notice) {
            var fixed = data && typeof data.fixed !== 'undefined' ? data.fixed : 0;
            var skipped = data && typeof data.skipped !== 'undefined' ? data.skipped : 0;
            var errors = data && typeof data.errors !== 'undefined' ? data.errors : 0;
            var redirects = data && typeof data.redirects_created !== 'undefined' ? data.redirects_created : 0;
            var updates = data && typeof data.redirect_updates !== 'undefined' ? data.redirect_updates : 0;
            var cls = errors > 0 ? 'notice notice-error' : 'notice notice-success';
            var details = '';
            if (redirects || updates) {
              details = '<br/>Redirects created: ' + redirects + '. Internal links updated: ' + updates + '.';
            }
            notice.innerHTML =
              '<div class="' + cls + '"><p>' +
              'Bulk Action Complete: ' + fixed + ' fixed, ' + skipped + ' skipped, ' + errors + ' errors.' +
              details +
              '</p></div>';
            if (errors > 0) {
              showToast('Some fixes failed. Check the log.', 'error');
            } else {
              showToast('Bulk fixes completed.', 'success');
            }
          }
        })
        .catch(function () {
          updateBulkProgress(fill, textEl, 100);
          btn.disabled = false;
          btn.classList.remove('is-loading');
          if (btn.dataset.originalLabel) {
            btn.textContent = btn.dataset.originalLabel;
          }
          if (notice) {
            notice.innerHTML = '<div class="notice notice-error"><p>Bulk fix failed. Please try again.</p></div>';
          }
          showToast('Bulk fix failed. Please try again.', 'error');
        });
    });
  }

  function initBulkCtr() {
    var btn = document.querySelector('.aiseo-bulk-ctr-btn');
    if (!btn) {
      return;
    }
    var progress = document.querySelector('.aiseo-ctr-progress');
    var fill = progress ? progress.querySelector('.aiseo-progress-fill') : null;
    var textEl = progress ? progress.querySelector('.aiseo-ctr-progress-text') : null;
    var notice = document.querySelector('.aiseo-ctr-notice');

    btn.addEventListener('click', function (event) {
      event.preventDefault();
      var count = parseInt(btn.getAttribute('data-count') || '0', 10);
      if (!count) {
        return;
      }
      if (!btn.dataset.originalLabel) {
        btn.dataset.originalLabel = btn.textContent;
      }
      btn.disabled = true;
      btn.classList.add('is-loading');
      btn.textContent = 'Processing...';
      if (progress) {
        progress.style.display = 'block';
      }
      updateBulkProgress(fill, textEl, 20);

      var form = new FormData();
      form.append('action', 'aiseo_bulk_optimize_low_ctr');
      form.append('nonce', btn.getAttribute('data-nonce') || '');

      fetch(window.ajaxurl, {
        method: 'POST',
        credentials: 'same-origin',
        body: form
      })
        .then(parseJsonSafe)
        .then(function (data) {
          updateBulkProgress(fill, textEl, 100);
          btn.disabled = false;
          btn.classList.remove('is-loading');
          if (btn.dataset.originalLabel) {
            btn.textContent = btn.dataset.originalLabel;
          }

          if (notice) {
            if (!data || !data.success) {
              var msg = data && data.data && data.data.message ? data.data.message : 'Bulk optimize failed.';
              notice.innerHTML = '<div class="notice notice-error"><p>' + msg + '</p></div>';
              showToast(msg, 'error');
              return;
            }

            var payload = data.data || {};
            var processed = typeof payload.processed !== 'undefined' ? payload.processed : 0;
            var created = typeof payload.created !== 'undefined' ? payload.created : 0;
            var skipped = typeof payload.skipped !== 'undefined' ? payload.skipped : 0;
            var errors = typeof payload.errors !== 'undefined' ? payload.errors : 0;
            var cls = errors > 0 ? 'notice notice-error' : 'notice notice-success';
            notice.innerHTML =
              '<div class="' + cls + '"><p>' +
              'Bulk CTR optimize complete: ' + created + ' suggestions created, ' + skipped + ' skipped, ' + errors + ' errors.' +
              ' (Processed ' + processed + ')' +
              '</p></div>';
            if (errors > 0) {
              showToast('Some CTR optimizations failed.', 'error');
            } else {
              showToast('CTR suggestions created.', 'success');
            }
          }
        })
        .catch(function () {
          updateBulkProgress(fill, textEl, 100);
          btn.disabled = false;
          btn.classList.remove('is-loading');
          if (btn.dataset.originalLabel) {
            btn.textContent = btn.dataset.originalLabel;
          }
          if (notice) {
            notice.innerHTML = '<div class="notice notice-error"><p>Bulk optimize failed. Please try again.</p></div>';
          }
          showToast('Bulk optimize failed. Please try again.', 'error');
        });
    });
  }

  function initGapFill() {
    var modal = document.getElementById('aiseo-gap-modal');
    var buttons = document.querySelectorAll('.aiseo-gap-fill-btn');
    if (!modal || !buttons.length) {
      return;
    }

    var headingEl = modal.querySelector('.aiseo-gap-heading');
    var contentEl = modal.querySelector('.aiseo-gap-content');
    var insertionEl = modal.querySelector('.aiseo-gap-insertion');
    var statusEl = modal.querySelector('.aiseo-modal-status');
    var insertBtn = modal.querySelector('.aiseo-gap-insert-btn');
    var copyBtn = modal.querySelector('.aiseo-gap-copy-btn');
    var closeBtns = modal.querySelectorAll('.aiseo-modal-close');
    var backdrop = modal.querySelector('.aiseo-modal-backdrop');

    function openModal() {
      modal.classList.add('is-open');
    }

    function closeModal() {
      modal.classList.remove('is-open');
    }

    function setStatus(message, type) {
      if (!statusEl) {
        return;
      }
      var cls = type === 'error' ? 'aiseo-modal-status error' : 'aiseo-modal-status success';
      statusEl.className = cls;
      statusEl.textContent = message || '';
    }

    function setLoadingState(isLoading) {
      if (insertBtn) {
        insertBtn.disabled = !!isLoading;
      }
    }

    if (backdrop) {
      backdrop.addEventListener('click', closeModal);
    }
    closeBtns.forEach(function (btn) {
      btn.addEventListener('click', closeModal);
    });

    buttons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var issueId = btn.getAttribute('data-issue-id');
        var nonce = btn.getAttribute('data-nonce');
        if (!issueId || !nonce) {
          return;
        }

        btn.disabled = true;
        setStatus('Generating content...', 'success');
        if (headingEl) {
          headingEl.textContent = '';
        }
        if (contentEl) {
          contentEl.value = '';
        }
        if (insertionEl) {
          insertionEl.textContent = '';
        }
        modal.dataset.issueId = issueId;
        openModal();

        var form = new FormData();
        form.append('action', 'aiseo_generate_gap_content');
        form.append('nonce', nonce);
        form.append('issue_id', issueId);

        fetch(window.ajaxurl, {
          method: 'POST',
          credentials: 'same-origin',
          body: form
        })
        .then(parseJsonSafe)
        .then(function (data) {
          btn.disabled = false;
          if (!data || !data.success) {
            var message = data && data.data && data.data.message ? data.data.message : 'AI generation failed.';
            setStatus(message, 'error');
            showToast(message, 'error');
            return;
          }

            var payload = data.data || {};
            modal.dataset.issueId = payload.issue_id || issueId;
            modal.dataset.heading = payload.heading || '';
            modal.dataset.content = payload.content || '';
            modal.dataset.insertionPoint = payload.insertion_point || '';

            if (headingEl) {
              headingEl.textContent = payload.heading || '';
            }
            if (contentEl) {
              contentEl.value = payload.content || '';
            }
            if (insertionEl) {
              insertionEl.textContent = payload.insertion_point || '';
            }
            setStatus('Content ready. Review and insert when ready.', 'success');
          })
          .catch(function () {
            btn.disabled = false;
            setStatus('AI generation failed. Please try again.', 'error');
            showToast('AI Service Busy. Please try again.', 'error');
          });
      });
    });

    if (copyBtn) {
      copyBtn.addEventListener('click', function () {
        var heading = modal.dataset.heading || '';
        var content = modal.dataset.content || '';
        var text = heading ? heading + '\n\n' + content : content;
        if (!text) {
          return;
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(text).then(function () {
            setStatus('Copied to clipboard.', 'success');
          });
        }
      });
    }

    if (insertBtn) {
      insertBtn.addEventListener('click', function () {
        var issueId = modal.dataset.issueId;
        var heading = modal.dataset.heading;
        var content = modal.dataset.content;
        var insertionPoint = modal.dataset.insertionPoint || '';
        var nonce = modal.getAttribute('data-insert-nonce');
        if (!issueId || !heading || !content || !nonce) {
          setStatus('Missing content to insert.', 'error');
          return;
        }

        setLoadingState(true);
        setStatus('Inserting content...', 'success');
        insertBtn.classList.add('is-loading');
        if (!insertBtn.dataset.originalLabel) {
          insertBtn.dataset.originalLabel = insertBtn.textContent;
        }
        insertBtn.textContent = 'Processing...';

        var form = new FormData();
        form.append('action', 'aiseo_insert_gap_content');
        form.append('nonce', nonce);
        form.append('issue_id', issueId);
        form.append('heading', heading);
        form.append('content', content);
        form.append('insertion_point', insertionPoint);

        fetch(window.ajaxurl, {
          method: 'POST',
          credentials: 'same-origin',
          body: form
        })
          .then(parseJsonSafe)
          .then(function (data) {
            setLoadingState(false);
            insertBtn.classList.remove('is-loading');
            if (insertBtn.dataset.originalLabel) {
              insertBtn.textContent = insertBtn.dataset.originalLabel;
            }
            if (!data || !data.success) {
              var message = data && data.data && data.data.message ? data.data.message : 'Insert failed.';
              setStatus(message, 'error');
              showToast(message, 'error');
              return;
            }
            setStatus('Content inserted successfully.', 'success');
            showToast('Content inserted successfully.', 'success');
          })
          .catch(function () {
            setLoadingState(false);
            insertBtn.classList.remove('is-loading');
            if (insertBtn.dataset.originalLabel) {
              insertBtn.textContent = insertBtn.dataset.originalLabel;
            }
            setStatus('Insert failed. Please try again.', 'error');
            showToast('Insert failed. Please try again.', 'error');
          });
      });
    }
  }

  function initQuickOptimize() {
    var modal = document.getElementById('aiseo-quick-modal');
    var buttons = document.querySelectorAll('.aiseo-quick-optimize-btn');
    if (!modal || !buttons.length) {
      return;
    }

    var headingEl = modal.querySelector('.aiseo-quick-title');
    var loadingEl = modal.querySelector('.aiseo-quick-loading');
    var reviewEl = modal.querySelector('.aiseo-quick-review');
    var statusEl = modal.querySelector('.aiseo-modal-status');
    var applyBtn = modal.querySelector('.aiseo-quick-apply-btn');
    var refineBtn = modal.querySelector('.aiseo-quick-refine-btn');
    var closeBtns = modal.querySelectorAll('.aiseo-modal-close');
    var backdrop = modal.querySelector('.aiseo-modal-backdrop');

    var titleSection = modal.querySelector('.aiseo-quick-title-section');
    var metaSection = modal.querySelector('.aiseo-quick-meta-section');
    var snippetSection = modal.querySelector('.aiseo-quick-snippet-section');
    var introSection = modal.querySelector('.aiseo-quick-intro-section');
    var faqSection = modal.querySelector('.aiseo-quick-faq-section');

    var oldTitleEl = modal.querySelector('.aiseo-quick-old-title');
    var newTitleInput = modal.querySelector('.aiseo-quick-new-title');
    var titleCountEl = modal.querySelector('.aiseo-quick-title-count');
    var oldMetaEl = modal.querySelector('.aiseo-quick-old-meta');
    var newMetaTextarea = modal.querySelector('.aiseo-quick-new-meta');
    var metaCountEl = modal.querySelector('.aiseo-quick-meta-count');
    var introLabel = modal.querySelector('.aiseo-quick-intro-label');
    var oldIntroEl = modal.querySelector('.aiseo-quick-old-intro');
    var newIntroTextarea = modal.querySelector('.aiseo-quick-new-intro');
    var faqQuestionInput = modal.querySelector('.aiseo-quick-faq-question');
    var faqAnswerTextarea = modal.querySelector('.aiseo-quick-faq-answer');
    var snippetUrlEl = modal.querySelector('.aiseo-snippet-url');
    var snippetTitleEl = modal.querySelector('.aiseo-snippet-title');
    var snippetMetaEl = modal.querySelector('.aiseo-snippet-meta');

    var currentRow = null;

    function openModal() {
      modal.classList.add('is-open');
    }

    function closeModal() {
      modal.classList.remove('is-open');
      resetModal();
    }

    function setStatus(message, type) {
      if (!statusEl) {
        return;
      }
      var cls = type === 'error' ? 'aiseo-modal-status error' : 'aiseo-modal-status success';
      statusEl.className = cls;
      statusEl.textContent = message || '';
    }

    function setLoading(isLoading) {
      if (loadingEl) {
        loadingEl.style.display = isLoading ? 'block' : 'none';
      }
      if (reviewEl) {
        reviewEl.style.display = isLoading ? 'none' : 'block';
      }
      if (applyBtn) {
        applyBtn.disabled = !!isLoading;
      }
      if (refineBtn) {
        refineBtn.disabled = !!isLoading;
      }
    }

    function resetModal() {
      if (headingEl) {
        headingEl.textContent = 'Optimization Suggestion';
      }
      if (oldTitleEl) {
        oldTitleEl.textContent = '';
      }
      if (newTitleInput) {
        newTitleInput.value = '';
      }
      if (titleCountEl) {
        titleCountEl.textContent = '0';
        titleCountEl.classList.remove('is-over');
      }
      if (oldMetaEl) {
        oldMetaEl.textContent = '';
      }
      if (newMetaTextarea) {
        newMetaTextarea.value = '';
      }
      if (metaCountEl) {
        metaCountEl.textContent = '0';
        metaCountEl.classList.remove('is-over');
      }
      if (oldIntroEl) {
        oldIntroEl.textContent = '';
      }
      if (newIntroTextarea) {
        newIntroTextarea.value = '';
      }
      if (faqQuestionInput) {
        faqQuestionInput.value = '';
      }
      if (faqAnswerTextarea) {
        faqAnswerTextarea.value = '';
      }
      if (titleSection) {
        titleSection.style.display = 'none';
      }
      if (metaSection) {
        metaSection.style.display = 'none';
      }
      if (snippetSection) {
        snippetSection.style.display = 'none';
      }
      if (introSection) {
        introSection.style.display = 'none';
      }
      if (faqSection) {
        faqSection.style.display = 'none';
      }
      modal.dataset.issueId = '';
      modal.dataset.fixType = '';
      modal.dataset.oldIntro = '';
      modal.dataset.optimizeNonce = '';
      modal.dataset.snippetUrl = '';
      currentRow = null;
      setStatus('', 'success');
      setLoading(true);
    }

    function updateCounter(el, value, limit) {
      if (!el) {
        return;
      }
      var length = value ? value.length : 0;
      el.textContent = String(length);
      if (length > limit) {
        el.classList.add('is-over');
      } else {
        el.classList.remove('is-over');
      }
    }

    function updateSnippetPreview() {
      if (!snippetSection) {
        return;
      }
      var titleValue = newTitleInput ? newTitleInput.value : '';
      var metaValue = newMetaTextarea ? newMetaTextarea.value : '';
      var fallbackTitle = oldTitleEl ? oldTitleEl.textContent : '';
      var fallbackMeta = oldMetaEl ? oldMetaEl.textContent : '';
      var urlValue = modal.dataset.snippetUrl || '';

      if (snippetUrlEl) {
        snippetUrlEl.textContent = urlValue;
      }
      if (snippetTitleEl) {
        snippetTitleEl.textContent = titleValue || fallbackTitle || '';
      }
      if (snippetMetaEl) {
        var metaText = metaValue || fallbackMeta || '';
        if (metaText) {
          var now = new Date();
          var dateLabel = now.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
          snippetMetaEl.textContent = dateLabel + ' - ' + metaText;
        } else {
          snippetMetaEl.textContent = '';
        }
      }

      updateCounter(titleCountEl, titleValue || fallbackTitle, 60);
      updateCounter(metaCountEl, metaValue || fallbackMeta, 155);
    }

    if (backdrop) {
      backdrop.addEventListener('click', closeModal);
    }
    closeBtns.forEach(function (btn) {
      btn.addEventListener('click', closeModal);
    });
    if (newTitleInput) {
      newTitleInput.addEventListener('input', updateSnippetPreview);
    }
    if (newMetaTextarea) {
      newMetaTextarea.addEventListener('input', updateSnippetPreview);
    }

    function requestOptimize(issueId, nonce, force, sourceBtn) {
      if (!issueId || !nonce) {
        return;
      }
      if (sourceBtn) {
        sourceBtn.disabled = true;
      }

      modal.dataset.issueId = issueId;
      modal.dataset.optimizeNonce = nonce;
      setStatus('Analyzing content & generating suggestions...', 'success');
      setLoading(true);
      if (titleSection) {
        titleSection.style.display = 'none';
      }
      if (metaSection) {
        metaSection.style.display = 'none';
      }
      if (snippetSection) {
        snippetSection.style.display = 'none';
      }
      if (introSection) {
        introSection.style.display = 'none';
      }
      if (faqSection) {
        faqSection.style.display = 'none';
      }
      openModal();

      var form = new FormData();
      form.append('action', 'aiseo_quick_optimize');
      form.append('nonce', nonce);
      form.append('issue_id', issueId);
      if (force) {
        form.append('refine', '1');
      }

      fetch(window.ajaxurl, {
        method: 'POST',
        credentials: 'same-origin',
        body: form
      })
        .then(parseJsonSafe)
        .then(function (data) {
          if (sourceBtn) {
            sourceBtn.disabled = false;
          }
          if (!data || !data.success) {
            var message = data && data.data && data.data.message ? data.data.message : 'AI analysis failed.';
            setStatus(message, 'error');
            showToast(message, 'error');
            setLoading(false);
            return;
          }

          var payload = data.data || {};
          modal.dataset.issueId = payload.issue_id || issueId;
          modal.dataset.fixType = payload.fix_type || '';
          modal.dataset.oldIntro = payload.old_intro || '';
          modal.dataset.snippetUrl = payload.url || '';

          if (headingEl) {
            var keyword = payload.keyword ? ' for "' + payload.keyword + '"' : '';
            headingEl.textContent = 'Optimization Suggestion' + keyword;
          }

          if (payload.new_title && titleSection) {
            titleSection.style.display = 'block';
            if (oldTitleEl) {
              oldTitleEl.textContent = payload.old_title || '';
            }
            if (newTitleInput) {
              newTitleInput.value = payload.new_title || '';
            }
          }

          if ((payload.new_meta || payload.old_meta) && metaSection) {
            metaSection.style.display = 'block';
            if (oldMetaEl) {
              oldMetaEl.textContent = payload.old_meta || '';
            }
            if (newMetaTextarea) {
              newMetaTextarea.value = payload.new_meta || '';
            }
          }

          if (snippetSection && (payload.new_title || payload.new_meta || payload.old_meta)) {
            snippetSection.style.display = 'block';
          }

          if (payload.new_intro && introSection) {
            introSection.style.display = 'block';
            if (introLabel) {
              introLabel.textContent = payload.intro_label || 'Introduction';
            }
            if (oldIntroEl) {
              oldIntroEl.textContent = payload.old_intro || '';
            }
            if (newIntroTextarea) {
              newIntroTextarea.value = payload.new_intro || '';
            }
          }

          if ((payload.faq_question || payload.faq_answer) && faqSection) {
            faqSection.style.display = 'block';
            if (faqQuestionInput) {
              faqQuestionInput.value = payload.faq_question || '';
            }
            if (faqAnswerTextarea) {
              faqAnswerTextarea.value = payload.faq_answer || '';
            }
          }

          updateSnippetPreview();

          setLoading(false);
          setStatus('Review the suggestion and apply when ready.', 'success');
        })
        .catch(function () {
          if (sourceBtn) {
            sourceBtn.disabled = false;
          }
          setLoading(false);
          setStatus('AI analysis failed. Please try again.', 'error');
          showToast('AI Service Busy. Please try again.', 'error');
        });
    }

    buttons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var issueId = btn.getAttribute('data-issue-id');
        var nonce = btn.getAttribute('data-nonce');
        currentRow = btn.closest('tr') || btn.closest('.aiseo-opportunity-card');
        requestOptimize(issueId, nonce, false, btn);
      });
    });

    if (refineBtn) {
      refineBtn.addEventListener('click', function () {
        var issueId = modal.dataset.issueId;
        var nonce = modal.dataset.optimizeNonce || '';
        if (!issueId || !nonce) {
          setStatus('Missing issue data to refine.', 'error');
          return;
        }
        requestOptimize(issueId, nonce, true, refineBtn);
      });
    }

    if (applyBtn) {
      applyBtn.addEventListener('click', function () {
        var issueId = modal.dataset.issueId;
        var nonce = modal.getAttribute('data-apply-nonce');
        if (!issueId || !nonce) {
          setStatus('Missing issue data.', 'error');
          return;
        }

        var form = new FormData();
        form.append('action', 'aiseo_quick_apply_fix');
        form.append('nonce', nonce);
        form.append('issue_id', issueId);

        if (titleSection && titleSection.style.display !== 'none') {
          form.append('new_title', newTitleInput ? newTitleInput.value : '');
        }
        if (metaSection && metaSection.style.display !== 'none') {
          form.append('new_meta', newMetaTextarea ? newMetaTextarea.value : '');
        }
        if (introSection && introSection.style.display !== 'none') {
          form.append('new_intro', newIntroTextarea ? newIntroTextarea.value : '');
          form.append('old_intro', modal.dataset.oldIntro || '');
        }
        if (faqSection && faqSection.style.display !== 'none') {
          form.append('faq_question', faqQuestionInput ? faqQuestionInput.value : '');
          form.append('faq_answer', faqAnswerTextarea ? faqAnswerTextarea.value : '');
        }

        applyBtn.disabled = true;
        applyBtn.classList.add('is-loading');
        if (!applyBtn.dataset.originalLabel) {
          applyBtn.dataset.originalLabel = applyBtn.textContent;
        }
        applyBtn.textContent = 'Processing...';
        setStatus('Applying fix...', 'success');

        fetch(window.ajaxurl, {
          method: 'POST',
          credentials: 'same-origin',
          body: form
        })
          .then(parseJsonSafe)
          .then(function (data) {
            applyBtn.disabled = false;
            applyBtn.classList.remove('is-loading');
            if (applyBtn.dataset.originalLabel) {
              applyBtn.textContent = applyBtn.dataset.originalLabel;
            }
            if (!data || !data.success) {
              var message = data && data.data && data.data.message ? data.data.message : 'Apply failed.';
              setStatus(message, 'error');
              showToast(message, 'error');
              return;
            }
            setStatus('Fix applied successfully.', 'success');
            showToast('Fix applied successfully.', 'success');
            if (currentRow) {
              currentRow.classList.add('aiseo-row-fixed');
              var actionCell = currentRow.querySelector('.aiseo-actions');
              if (!actionCell && currentRow.classList.contains('aiseo-opportunity-card')) {
                actionCell = currentRow.querySelector('.aiseo-opportunity-actions');
              }
              if (actionCell) {
                actionCell.innerHTML = '<span class="aiseo-badge aiseo-badge--success">Fixed</span>';
              }
            }
          })
          .catch(function () {
            applyBtn.disabled = false;
            applyBtn.classList.remove('is-loading');
            if (applyBtn.dataset.originalLabel) {
              applyBtn.textContent = applyBtn.dataset.originalLabel;
            }
            setStatus('Apply failed. Please try again.', 'error');
            showToast('Apply failed. Please try again.', 'error');
          });
      });
    }
  }

  function initFormGuards() {
    var forms = document.querySelectorAll('.aiseo-inline-form, .aiseo-inline');
    if (!forms.length) {
      return;
    }
    forms.forEach(function (form) {
      form.addEventListener('submit', function () {
        var btn = form.querySelector('button, input[type="submit"]');
        if (!btn) {
          return;
        }
        if (btn.disabled) {
          return;
        }
        btn.disabled = true;
        btn.classList.add('is-loading');
        if (btn.tagName === 'BUTTON') {
          btn.dataset.originalLabel = btn.textContent;
          btn.textContent = 'Processing...';
        } else if (btn.value) {
          btn.dataset.originalLabel = btn.value;
          btn.value = 'Processing...';
        }
      });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initProgressBars);
    document.addEventListener('DOMContentLoaded', initBulkFix);
    document.addEventListener('DOMContentLoaded', initBulkCtr);
    document.addEventListener('DOMContentLoaded', initGapFill);
    document.addEventListener('DOMContentLoaded', initQuickOptimize);
    document.addEventListener('DOMContentLoaded', initFormGuards);
  } else {
    initProgressBars();
    initBulkFix();
    initBulkCtr();
    initGapFill();
    initQuickOptimize();
    initFormGuards();
  }
})();
