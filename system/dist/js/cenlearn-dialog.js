/**
 * CenLearn Universal Modern Dialog Engine
 * Automatically upgrades all browser alerts & confirms across the LMS with a sleek modern UI.
 */
(function(window, document) {
  'use strict';

  // Inject Modern Dialog CSS Styles
  var style = document.createElement('style');
  style.id = 'cenlearn-dialog-styles';
  style.textContent = `
    .cl-universal-overlay {
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.68);
      backdrop-filter: blur(8px);
      -webkit-backdrop-filter: blur(8px);
      display: flex;
      align-items: center;
      justify-content: center;
      z-index: 9999999;
      opacity: 0;
      pointer-events: none;
      transition: opacity 0.24s cubic-bezier(0.16, 1, 0.3, 1);
      padding: 16px;
      font-family: 'Inter', system-ui, -apple-system, sans-serif;
      box-sizing: border-box;
    }
    .cl-universal-overlay.cl-open {
      opacity: 1;
      pointer-events: all;
    }
    .cl-universal-box {
      background: #ffffff;
      border-radius: 22px;
      width: 100%;
      max-width: 440px;
      padding: 30px 26px 26px;
      box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.3), 0 0 0 1px rgba(0, 0, 0, 0.05);
      text-align: center;
      transform: scale(0.92) translateY(12px);
      transition: transform 0.24s cubic-bezier(0.34, 1.56, 0.64, 1);
      position: relative;
      box-sizing: border-box;
    }
    .cl-universal-overlay.cl-open .cl-universal-box {
      transform: scale(1) translateY(0);
    }
    .cl-universal-icon-wrap {
      width: 72px;
      height: 72px;
      border-radius: 50%;
      margin: 0 auto 18px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 30px;
      position: relative;
      transition: all 0.3s ease;
    }
    .cl-universal-icon-wrap.success {
      background: linear-gradient(135deg, #dcfce7 0%, #f0fdf4 100%);
      color: #16a34a;
      box-shadow: 0 0 0 8px rgba(22, 163, 74, 0.12);
    }
    .cl-universal-icon-wrap.error {
      background: linear-gradient(135deg, #fee2e2 0%, #fef2f2 100%);
      color: #dc2626;
      box-shadow: 0 0 0 8px rgba(220, 38, 38, 0.12);
    }
    .cl-universal-icon-wrap.warning {
      background: linear-gradient(135deg, #fef3c7 0%, #fffbeb 100%);
      color: #d97706;
      box-shadow: 0 0 0 8px rgba(217, 119, 6, 0.12);
    }
    .cl-universal-icon-wrap.info {
      background: linear-gradient(135deg, #dbeafe 0%, #eff6ff 100%);
      color: #2563eb;
      box-shadow: 0 0 0 8px rgba(37, 99, 235, 0.12);
    }
    .cl-universal-title {
      font-size: 19px;
      font-weight: 800;
      color: #0f172a;
      margin: 0 0 10px;
      letter-spacing: -0.02em;
      line-height: 1.3;
    }
    .cl-universal-desc {
      font-size: 14px;
      line-height: 1.6;
      color: #475569;
      margin: 0 0 24px;
      max-height: 360px;
      overflow-y: auto;
      word-break: break-word;
      text-align: center;
    }
    .cl-universal-desc p {
      margin: 0 0 8px;
    }
    .cl-universal-desc p:last-child {
      margin-bottom: 0;
    }
    .cl-universal-desc strong {
      color: #0f172a;
      font-weight: 700;
    }
    .cl-universal-desc code {
      background: #f1f5f9;
      padding: 2px 6px;
      border-radius: 4px;
      color: #0f172a;
      font-size: 12.5px;
    }
    .cl-universal-actions {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 12px;
    }
    .cl-universal-btn {
      flex: 1;
      padding: 11px 18px;
      border-radius: 12px;
      font-size: 14px;
      font-weight: 700;
      font-family: 'Inter', system-ui, -apple-system, sans-serif;
      cursor: pointer;
      border: none;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      transition: all 0.18s ease;
      min-height: 44px;
      user-select: none;
      outline: none;
    }
    .cl-universal-btn:active {
      transform: scale(0.98);
    }
    .cl-universal-btn-cancel {
      background: #f1f5f9;
      color: #475569;
      border: 1px solid #e2e8f0;
    }
    .cl-universal-btn-cancel:hover {
      background: #e2e8f0;
      color: #0f172a;
    }
    .cl-universal-btn-primary {
      background: linear-gradient(135deg, #3b82f6, #1d4ed8);
      color: #ffffff;
      box-shadow: 0 4px 14px rgba(37, 99, 235, 0.35);
    }
    .cl-universal-btn-primary:hover {
      background: linear-gradient(135deg, #2563eb, #1e40af);
      box-shadow: 0 6px 18px rgba(37, 99, 235, 0.45);
    }
    .cl-universal-btn-success {
      background: linear-gradient(135deg, #10b981, #059669);
      color: #ffffff;
      box-shadow: 0 4px 14px rgba(16, 185, 129, 0.35);
    }
    .cl-universal-btn-success:hover {
      background: linear-gradient(135deg, #059669, #047857);
      box-shadow: 0 6px 18px rgba(16, 185, 129, 0.45);
    }
    .cl-universal-btn-danger {
      background: linear-gradient(135deg, #ef4444, #dc2626);
      color: #ffffff;
      box-shadow: 0 4px 14px rgba(239, 68, 68, 0.35);
    }
    .cl-universal-btn-danger:hover {
      background: linear-gradient(135deg, #dc2626, #b91c1c);
      box-shadow: 0 6px 18px rgba(239, 68, 68, 0.45);
    }
    .cl-universal-btn-warning {
      background: linear-gradient(135deg, #f59e0b, #d97706);
      color: #ffffff;
      box-shadow: 0 4px 14px rgba(245, 158, 11, 0.35);
    }
    .cl-universal-btn-warning:hover {
      background: linear-gradient(135deg, #d97706, #b45309);
      box-shadow: 0 6px 18px rgba(245, 158, 11, 0.45);
    }
  `;
  if (!document.getElementById('cenlearn-dialog-styles')) {
    document.head.appendChild(style);
  }

  // DOM Elements
  var overlayEl = null;
  var iconWrapEl = null;
  var iconEl = null;
  var titleEl = null;
  var descEl = null;
  var actionsEl = null;
  var cancelBtnEl = null;
  var confirmBtnEl = null;

  var currentCallback = null;
  var currentCancelCallback = null;
  var dialogQueue = [];
  var isDialogOpen = false;

  function ensureDialogDOM() {
    if (overlayEl) return;

    overlayEl = document.createElement('div');
    overlayEl.className = 'cl-universal-overlay';
    overlayEl.id = 'clUniversalDialog';
    overlayEl.setAttribute('role', 'dialog');
    overlayEl.setAttribute('aria-modal', 'true');

    overlayEl.innerHTML = `
      <div class="cl-universal-box">
        <div class="cl-universal-icon-wrap" id="clDialogIconWrap">
          <i id="clDialogIcon" class="fa fa-info-circle"></i>
        </div>
        <h3 class="cl-universal-title" id="clDialogTitle">Notice</h3>
        <div class="cl-universal-desc" id="clDialogDesc"></div>
        <div class="cl-universal-actions" id="clDialogActions">
          <button type="button" class="cl-universal-btn cl-universal-btn-cancel" id="clDialogCancelBtn">Cancel</button>
          <button type="button" class="cl-universal-btn cl-universal-btn-primary" id="clDialogConfirmBtn">OK</button>
        </div>
      </div>
    `;

    document.body.appendChild(overlayEl);

    iconWrapEl = document.getElementById('clDialogIconWrap');
    iconEl = document.getElementById('clDialogIcon');
    titleEl = document.getElementById('clDialogTitle');
    descEl = document.getElementById('clDialogDesc');
    actionsEl = document.getElementById('clDialogActions');
    cancelBtnEl = document.getElementById('clDialogCancelBtn');
    confirmBtnEl = document.getElementById('clDialogConfirmBtn');

    cancelBtnEl.addEventListener('click', function(e) {
      e.preventDefault();
      closeDialog(false);
    });

    confirmBtnEl.addEventListener('click', function(e) {
      e.preventDefault();
      closeDialog(true);
    });

    overlayEl.addEventListener('click', function(e) {
      if (e.target === overlayEl) {
        if (cancelBtnEl.style.display !== 'none') {
          closeDialog(false);
        } else {
          closeDialog(true);
        }
      }
    });

    document.addEventListener('keydown', function(e) {
      if (!isDialogOpen) return;
      if (e.key === 'Escape') {
        e.preventDefault();
        if (cancelBtnEl.style.display !== 'none') {
          closeDialog(false);
        } else {
          closeDialog(true);
        }
      } else if (e.key === 'Enter') {
        e.preventDefault();
        closeDialog(true);
      }
    });
  }

  function detectType(message, customType) {
    if (customType) return customType;
    var lower = String(message || '').toLowerCase();
    if (lower.includes('success') || lower.includes('copied') || lower.includes('verified') || lower.includes('published') || lower.includes('saved') || lower.includes('joined') || lower.includes('created') || lower.includes('restored') || lower.includes('done')) {
      return 'success';
    }
    if (lower.includes('error') || lower.includes('fail') || lower.includes('cannot') || lower.includes('unable') || lower.includes('denied') || lower.includes('delete') || lower.includes('remove') || lower.includes('end ') || lower.includes('disconnect')) {
      return 'error';
    }
    if (lower.includes('please') || lower.includes('select') || lower.includes('enter') || lower.includes('require') || lower.includes('warning') || lower.includes('incomplete') || lower.includes('missing') || lower.includes('invalid') || lower.includes('check')) {
      return 'warning';
    }
    return 'info';
  }

  function getDefaultTitle(type) {
    switch (type) {
      case 'success': return 'Success';
      case 'error': return 'Notice';
      case 'warning': return 'Attention';
      case 'info':
      default: return 'Notification';
    }
  }

  function getDefaultIcon(type) {
    switch (type) {
      case 'success': return 'fa-check-circle';
      case 'error': return 'fa-times-circle';
      case 'warning': return 'fa-exclamation-triangle';
      case 'info':
      default: return 'fa-info-circle';
    }
  }

  function getButtonClass(type) {
    switch (type) {
      case 'success': return 'cl-universal-btn-success';
      case 'error': return 'cl-universal-btn-danger';
      case 'warning': return 'cl-universal-btn-warning';
      case 'info':
      default: return 'cl-universal-btn-primary';
    }
  }

  function escapeHtml(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function formatMessage(msg) {
    if (!msg) return '';
    var escaped = escapeHtml(msg);
    // Convert newlines to breaks
    return escaped.replace(/\n\n/g, '<br><br>').replace(/\n/g, '<br>');
  }

  function openDialog(options) {
    ensureDialogDOM();

    if (isDialogOpen) {
      dialogQueue.push(options);
      return;
    }

    isDialogOpen = true;
    var type = detectType(options.message, options.type);
    var title = options.title || getDefaultTitle(type);
    var icon = options.icon || getDefaultIcon(type);
    var btnClass = options.confirmClass || getButtonClass(type);

    iconWrapEl.className = 'cl-universal-icon-wrap ' + type;
    iconEl.className = 'fa ' + icon;
    titleEl.textContent = title;
    descEl.innerHTML = formatMessage(options.message);

    if (options.isConfirm) {
      cancelBtnEl.style.display = 'inline-flex';
      cancelBtnEl.textContent = options.cancelText || 'Cancel';
      confirmBtnEl.className = 'cl-universal-btn ' + btnClass;
      confirmBtnEl.innerHTML = (options.confirmIcon ? '<i class="fa ' + options.confirmIcon + '"></i> ' : '') + '<span>' + (options.confirmText || 'Proceed') + '</span>';
    } else {
      cancelBtnEl.style.display = 'none';
      confirmBtnEl.className = 'cl-universal-btn ' + btnClass;
      confirmBtnEl.innerHTML = '<span>' + (options.confirmText || 'OK') + '</span>';
    }

    currentCallback = options.onConfirm || options.onOk || null;
    currentCancelCallback = options.onCancel || null;

    overlayEl.classList.add('cl-open');
    setTimeout(function() {
      if (confirmBtnEl) confirmBtnEl.focus();
    }, 50);
  }

  function closeDialog(isConfirmed) {
    if (!overlayEl) return;
    overlayEl.classList.remove('cl-open');
    isDialogOpen = false;

    var cb = isConfirmed ? currentCallback : currentCancelCallback;
    currentCallback = null;
    currentCancelCallback = null;

    if (typeof cb === 'function') {
      try {
        cb(isConfirmed);
      } catch (err) {
        console.error('[CenLearnDialog] Callback error:', err);
      }
    }

    if (dialogQueue.length > 0) {
      var next = dialogQueue.shift();
      setTimeout(function() {
        openDialog(next);
      }, 200);
    }
  }

  // Public CenDialog API
  var CenDialog = {
    alert: function(message, onOk, title, type) {
      if (typeof onOk === 'string') {
        var tempTitle = onOk;
        onOk = (typeof title === 'function') ? title : null;
        title = tempTitle;
      }
      openDialog({
        message: message,
        title: title,
        type: type,
        isConfirm: false,
        onOk: onOk
      });
    },
    confirm: function(message, onConfirm, onCancel, options) {
      var opts = options || {};
      openDialog({
        message: message,
        title: opts.title || 'Confirm Action',
        type: opts.type || (message.toLowerCase().includes('delete') ? 'error' : 'warning'),
        confirmText: opts.confirmText || (message.toLowerCase().includes('delete') ? 'Yes, Delete' : 'Proceed'),
        cancelText: opts.cancelText || 'Cancel',
        confirmIcon: opts.confirmIcon || (message.toLowerCase().includes('delete') ? 'fa-trash' : 'fa-check'),
        isConfirm: true,
        onConfirm: onConfirm,
        onCancel: onCancel
      });
    }
  };

  // Safe Universal Window Overrides
  window.CenDialog = CenDialog;
  window.cenAlert = CenDialog.alert;
  window.cenConfirm = CenDialog.confirm;

  // Overwrite window.alert so all legacy alerts look premium
  window.alert = function(message, titleOrCb, maybeCb) {
    var cb = null;
    var title = null;
    if (typeof titleOrCb === 'function') {
      cb = titleOrCb;
    } else if (typeof titleOrCb === 'string') {
      title = titleOrCb;
      if (typeof maybeCb === 'function') cb = maybeCb;
    }
    CenDialog.alert(message, cb, title);
  };

  // DOM Ready initialization
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', ensureDialogDOM);
  } else {
    ensureDialogDOM();
  }

})(window, document);
