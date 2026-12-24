var ADMIN_PATH = window.ADMIN_PATH || '/adiwira';
// public/adiwira/static/js/edit/quill.js
(function(){
  window.ADIWIRA = window.ADIWIRA || {};
  if (window.ADIWIRA.quill) return;
  let quill = null;
  let suppress = false;

  const quillTags = new Set([
    'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'sub', 'sup',
    'blockquote', 'pre', 'code', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
    'ul', 'ol', 'li', 'a', 'img', 'span', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
    'div', 'figure', 'figcaption'
  ]);
  const quillAttributes = {
    a: new Set(['href', 'title', 'target', 'rel']),
    img: new Set(['src', 'alt', 'title', 'width', 'height', 'data-caption', 'data-media-id', 'data-media-usage', 'data-media-slug', 'data-media-removed', 'data-media-overrides']),
    ol: new Set(['data-checked']),
    ul: new Set(['data-checked']),
    li: new Set(['data-checked']),
    table: new Set(['data-jyavani-table', 'contenteditable']),
    th: new Set(['colspan', 'rowspan']),
    td: new Set(['colspan', 'rowspan'])
  };
  const quillStyleProperties = new Set(['color', 'background-color']);
  const linkSeoRelTokens = new Set(['nofollow', 'sponsored', 'ugc']);
  const linkRelTokens = new Set(['nofollow', 'sponsored', 'ugc', 'noopener', 'noreferrer']);
  const tableLimits = window.JyavaniQuillTable && window.JyavaniQuillTable.limits || {};
  const TABLE_MAX_ROWS = Number.isInteger(tableLimits.rows) && tableLimits.rows > 0 ? tableLimits.rows : 100;
  const TABLE_MAX_COLUMNS = Number.isInteger(tableLimits.columns) && tableLimits.columns > 0 ? tableLimits.columns : 12;
  const TABLE_MAX_CELL_LENGTH = Number.isInteger(tableLimits.cellLength) && tableLimits.cellLength > 0 ? tableLimits.cellLength : 2000;
  const tableCellInlineTags = new Set([
    'br', 'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'sub', 'sup', 'code', 'a', 'span'
  ]);

  function isTableCellContentSupported(cell) {
    let hasList = false;
    let hasInlineContent = false;
    return Array.from(cell.childNodes).every(function (node) {
      if (node.nodeType === 3) {
        if (String(node.nodeValue || '').trim() === '') return true;
        hasInlineContent = true;
        return !hasList;
      }
      if (node.nodeType !== 1) return false;
      const tag = node.tagName.toLowerCase();
      if (tag === 'ol' || tag === 'ul') {
        if (hasInlineContent) return false;
        hasList = true;
        const items = Array.from(node.children);
        return items.length > 0 && items.every(function (item) {
          return item.tagName.toLowerCase() === 'li'
            && Array.from(item.querySelectorAll('*')).every(function (child) {
              return tableCellInlineTags.has(child.tagName.toLowerCase());
            });
        });
      }
      if (hasList || !tableCellInlineTags.has(tag)) return false;
      hasInlineContent = true;
      return Array.from(node.querySelectorAll('*')).every(function (child) {
        return tableCellInlineTags.has(child.tagName.toLowerCase());
      });
    });
  }

  function tableCellNormalizedLength(cell) {
    const directLists = Array.from(cell.children).filter(function (child) {
      const tag = child.tagName.toLowerCase();
      return tag === 'ol' || tag === 'ul';
    });
    if (directLists.length > 0) {
      const items = directLists.reduce(function (count, list) { return count + list.children.length; }, 0);
      return String(cell.textContent || '').length + items + Math.max(0, items - 1)
        + cell.querySelectorAll('br').length;
    }
    const structuralBreaks = Array.from(cell.querySelectorAll('br')).filter(function (br) {
      return !(br.parentNode === cell && cell.children.length === 1 && String(cell.textContent || '') === '');
    }).length;
    return String(cell.textContent || '').length + structuralBreaks;
  }

  function tableCellPlainText(cell) {
    const clone = cell.cloneNode(true);
    Array.from(clone.querySelectorAll('br')).forEach(function (br) { br.replaceWith('\n'); });
    Array.from(clone.querySelectorAll('li,p,div,h1,h2,h3,h4,h5,h6,blockquote,pre')).forEach(function (block) {
      block.appendChild(document.createTextNode('\n'));
    });
    return String(clone.textContent || '').split(/\n+/).map(function (line) {
      return line.trim();
    }).filter(Boolean).join('\n');
  }

  const protectedHtmlTags = new Set([
    'div', 'figure', 'figcaption', 'a', 'img', 'span', 'strong', 'b', 'em', 'i', 'u', 's',
    'strike', 'small', 'sub', 'sup', 'code', 'br'
  ]);
  const blockClassTags = new Set(['p', 'blockquote', 'pre', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'th', 'td']);
  const protectedBreakRootTags = new Set(['p', 'blockquote', 'pre', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6']);

  function hasSafeProtectedUrl(element, attribute) {
    const value = String(element.getAttribute(attribute) || '').trim();
    if (!value || !/^[a-z][a-z0-9+.-]*:/i.test(value)) return true;
    if (attribute === 'src' && /^data:image\//i.test(value)) return true;
    return /^(?:https?:|mailto:|tel:)/i.test(value);
  }

  function needsProtectedContainer(element) {
    const tag = element && element.tagName ? element.tagName.toLowerCase() : '';
    if (protectedBreakRootTags.has(tag)) return !!element.querySelector('br[class]');
    if (tag === 'ul' || tag === 'ol') {
      return !!element.querySelector('ul[class],ol[class],br[class]') || element.hasAttribute('class');
    }
    if (tag !== 'table') return false;
    if (element.querySelector('br[class]')) return true;
    return [element].concat(Array.from(element.querySelectorAll('thead,tbody,tfoot,tr,th,td'))).some(function (child) {
      if (!child.hasAttribute('class')) return false;
      if (child !== element) return true;
      return String(child.getAttribute('class') || '').split(/\s+/).filter(Boolean).some(function (className) {
        return className !== 'jy-editor-table';
      });
    });
  }

  function isSafeClassedContainer(element) {
    if (!needsProtectedContainer(element)) return false;
    return [element].concat(Array.from(element.querySelectorAll('*'))).every(function (child) {
      const tag = child.tagName.toLowerCase();
      if (!quillTags.has(tag) || tag === 'div' || tag === 'figure' || tag === 'figcaption') return false;
      if (tag === 'a' && child.hasAttribute('href') && !hasSafeProtectedUrl(child, 'href')) return false;
      if (tag === 'img' && child.hasAttribute('src') && !hasSafeProtectedUrl(child, 'src')) return false;
      return Array.from(child.attributes).every(function (attribute) {
        const name = attribute.name.toLowerCase();
        if (name === 'class') return true;
        if (name.startsWith('on') || name === 'style' || name === 'srcdoc') return false;
        const allowed = quillAttributes[tag];
        return !!allowed && allowed.has(name);
      });
    });
  }

  function isSafeProtectedRoot(element) {
    if (!element || element.nodeType !== 1) return false;
    const rootTag = element.tagName.toLowerCase();
    if (rootTag === 'ul' || rootTag === 'ol' || rootTag === 'table' || protectedBreakRootTags.has(rootTag)) {
      return isSafeClassedContainer(element);
    }
    if (rootTag === 'div') {
      const children = Array.from(element.children);
      if (children.length < 1 || children.some(function (child) { return child.tagName.toLowerCase() !== 'figure'; })) return false;
      if (Array.from(element.childNodes).some(function (node) {
        return node.nodeType !== 1 && node.nodeType !== 3
          || (node.nodeType === 3 && String(node.nodeValue || '').trim() !== '');
      })) return false;
    } else if (rootTag !== 'figure') {
      return false;
    }

    const elements = [element].concat(Array.from(element.querySelectorAll('*')));
    if (elements.some(function (child) {
      const tag = child.tagName.toLowerCase();
      if (!protectedHtmlTags.has(tag) || (tag === 'div' && child !== element)) return true;
      if (tag === 'figure' && child !== element
        && (rootTag !== 'div' || child.parentElement !== element)) return true;
      if (tag === 'figcaption'
        && (!child.parentElement || child.parentElement.tagName.toLowerCase() !== 'figure')) return true;
      if (tag === 'a' && !hasSafeProtectedUrl(child, 'href')) return true;
      if (tag === 'img' && !hasSafeProtectedUrl(child, 'src')) return true;
      return Array.from(child.attributes).some(function (attribute) {
        const name = attribute.name.toLowerCase();
        return name === 'style' || name.startsWith('on') || name === 'srcdoc';
      });
    })) return false;

    return Array.from(element.querySelectorAll('figure')).every(function (figure) {
      return Array.from(figure.children).every(function (child) {
        const tag = child.tagName.toLowerCase();
        return tag === 'img' || tag === 'a' || tag === 'figcaption';
      });
    });
  }

  const canonical = document.getElementById('content-textarea');
  const EDITOR_IMG_MAX_WIDTH = 560;
  const EDITOR_IMG_MAX_HEIGHT = 460;

  function stripXmlPreamble(html) {
    return String(html || '').replace(/^(?:\s*<\?xml\b[\s\S]*?\?>)+\s*/i, '');
  }

  function cleanExtraBreaks(html) {
    return stripXmlPreamble(html)
      .replace(/(<p><br><\/p>\s*){2,}/g, '<p><br></p>')
      .replace(/<p>\s*<\/p>/g, '')
      .replace(/<p><br><\/p>\s*(?=<(?:h[1-6]|blockquote|ul|ol|li|pre|table|div|section|figure|hr)[\s>])/gi, '')
      .replace(/(?:<p><br><\/p>\s*)+$/g, '')
      .replace(/(<br>\s*){3,}/g, '<br><br>');
  }

  function registerPreservedHtmlFormats() {
    if (typeof window.Quill !== 'function' || window.__jyavaniPreservedHtmlRegistered) return;
    const Parchment = window.Quill.import('parchment');
    const BlockEmbed = window.Quill.import('blots/block/embed');
    const BaseImage = window.Quill.import('formats/image');
    const blockClass = new Parchment.Attributor.Attribute('html-block-class', 'class', {
      scope: Parchment.Scope.BLOCK_ATTRIBUTE
    });
    const inlineClass = new Parchment.Attributor.Attribute('html-inline-class', 'class', {
      scope: Parchment.Scope.INLINE_ATTRIBUTE
    });

    const placementAttributes = ['title', 'data-caption', 'data-media-id', 'data-media-usage', 'data-media-slug', 'data-media-overrides'];
    class PreservedImage extends BaseImage {
      static formats(node) {
        const formats = super.formats(node);
        placementAttributes.forEach(name => {
          if (node.hasAttribute(name)) formats[name] = node.getAttribute(name);
        });
        if (node.hasAttribute('class')) formats['html-image-class'] = node.getAttribute('class');
        return formats;
      }

      format(name, value) {
        if (placementAttributes.includes(name)) {
          if (value != null && value !== false) this.domNode.setAttribute(name, value);
          else this.domNode.removeAttribute(name);
          return;
        }
        if (name === 'html-image-class') {
          if (value) this.domNode.setAttribute('class', value);
          else this.domNode.removeAttribute('class');
          return;
        }
        super.format(name, value);
      }
    }

    class ProtectedHtml extends BlockEmbed {
      static create(value) {
        const node = super.create();
        node.setAttribute('data-jyavani-protected-html', '1');
        node.setAttribute('contenteditable', 'false');
        node.innerHTML = String(value || '');
        return node;
      }

      static value(node) {
        return node.innerHTML;
      }
    }

    PreservedImage.blotName = 'image';
    PreservedImage.tagName = 'IMG';
    ProtectedHtml.blotName = 'protected-html';
    ProtectedHtml.tagName = 'DIV';
    ProtectedHtml.className = 'jy-protected-html';
    window.Quill.register(blockClass, true);
    window.Quill.register(inlineClass, true);
    window.Quill.register(PreservedImage, true);
    window.Quill.register(ProtectedHtml, true);
    window.__jyavaniPreservedHtmlRegistered = true;
  }

  function normalizeLinkRelValue(rel, target) {
    const tokens = String(rel || '').toLowerCase().split(/\s+/).filter(Boolean);
    const seo = [];
    ['nofollow', 'sponsored', 'ugc'].forEach(function (token) {
      if (tokens.includes(token)) seo.push(token);
    });
    if (String(target || '').toLowerCase() === '_blank') return seo.concat(['noopener', 'noreferrer']).join(' ');
    return seo.join(' ');
  }

  function linkTargetValue(link) {
    return link && String(link.getAttribute('target') || '').toLowerCase() === '_blank' ? '_blank' : '';
  }

  function linkSeoValue(link) {
    if (!link) return '';
    const rel = String(link.getAttribute('rel') || '').toLowerCase().split(/\s+/).filter(Boolean);
    return ['nofollow', 'sponsored', 'ugc'].find(function (token) { return rel.includes(token); }) || '';
  }

  function registerSeoLinkFormat() {
    if (typeof window.Quill !== 'function' || window.__jyavaniSeoLinkRegistered) return;
    const Parchment = window.Quill.import('parchment');
    const inlineScope = Parchment.Scope.INLINE_ATTRIBUTE;
    window.Quill.register(new Parchment.Attributor.Attribute('linkTarget', 'target', { scope: inlineScope }), true);
    window.Quill.register(new Parchment.Attributor.Attribute('linkRel', 'rel', { scope: inlineScope }), true);
    window.Quill.register(new Parchment.Attributor.Attribute('linkTitle', 'title', { scope: inlineScope }), true);
    window.__jyavaniSeoLinkRegistered = true;
  }

  function linkEditorStrings() {
    return Object.assign({
      title: 'Edit link',
      url: 'URL',
      titleField: 'Link title',
      seo: 'SEO relationship',
      follow: 'Follow (dofollow)',
      nofollow: 'Nofollow',
      sponsored: 'Sponsored',
      ugc: 'User-generated (UGC)',
      newTab: 'Open in new tab',
      newTabHint: 'Adds secure noopener and noreferrer attributes.',
      cancel: 'Cancel',
      apply: 'Apply',
      remove: 'Remove link',
      invalidUrl: 'Enter a valid link URL.',
      urlPlaceholder: 'https://example.com/page'
    }, window.jyavaniLinkEditorI18n || {});
  }

  function safeEditorLinkUrl(value) {
    const url = String(value || '').trim();
    if (!url) return false;
    if (/^(?:javascript|vbscript|data):/i.test(url)) return false;
    if (/^(?:https?:|mailto:|tel:)/i.test(url)) return true;
    return /^(?:\/|#|\?|\.\/?|\.\.\/|[^\s:]+(?:\/|\?|#))/i.test(url);
  }

  function installLinkEditor(instance) {
    if (!instance || instance.__jyavaniLinkEditorInstalled) return;
    const toolbar = instance.getModule && instance.getModule('toolbar');
    if (!toolbar || !toolbar.addHandler) return;
    const strings = linkEditorStrings();
    const editorContainer = instance.container;
    if (!editorContainer) return;
    let panel = null;
    let activeRange = null;
    let savedRange = null;
    let lastEditorRange = null;
    let selectionOverlay = null;

    function rememberSelection() {
      const range = instance.getSelection();
      if (range) {
        savedRange = { index: range.index, length: range.length };
        lastEditorRange = { index: range.index, length: range.length };
      }
    }

    function close() {
      if (!panel) return;
      panel.hidden = true;
      activeRange = null;
      if (selectionOverlay) {
        selectionOverlay.remove();
        selectionOverlay = null;
      }
    }

    function positionLinkEditor() {
      if (!panel || panel.hidden || !activeRange) return;
      const index = Math.max(0, activeRange.index);
      const length = Math.max(0, activeRange.length);
      const bounds = instance.getBounds(index, Math.max(length, 1));
      const editorRect = editorContainer.getBoundingClientRect();
      const viewportLeft = editorRect.left + bounds.left;
      const viewportTop = editorRect.top + bounds.top;
      const left = Math.max(8, Math.min(window.innerWidth - panel.offsetWidth - 8, viewportLeft));
      const belowTop = viewportTop + bounds.height + 8;
      const aboveTop = viewportTop - panel.offsetHeight - 8;
      const top = belowTop + panel.offsetHeight <= window.innerHeight - 8
        ? Math.max(8, belowTop)
        : Math.max(8, aboveTop);
      panel.style.left = left + 'px';
      panel.style.top = top + 'px';

      if (selectionOverlay && length > 0) {
        const startBounds = instance.getBounds(index, 1);
        const endBounds = instance.getBounds(index + length - 1, 1);
        const startLeft = editorRect.left + startBounds.left;
        const endRight = editorRect.left + endBounds.left + Math.max(2, endBounds.width);
        selectionOverlay.style.left = Math.max(0, startLeft) + 'px';
        selectionOverlay.style.top = Math.max(0, editorRect.top + startBounds.top) + 'px';
        selectionOverlay.style.width = Math.max(2, endRight - startLeft) + 'px';
        selectionOverlay.style.height = Math.max(18, startBounds.height) + 'px';
      }
    }

    function open(rangeOverride) {
      const currentRange = instance.getSelection(true);
      activeRange = rangeOverride || savedRange || currentRange || lastEditorRange || activeRange || { index: 0, length: 0 };
      savedRange = null;
      const index = Math.max(0, activeRange.index);
      const length = Math.max(0, activeRange.length);
      const current = instance.getFormat(index, Math.max(length, 1));
      const href = typeof current.link === 'string' ? current.link : '';
      const target = current.linkTarget === '_blank' ? '_blank' : '';
      const currentRel = String(current.linkRel || '').toLowerCase().split(/\s+/).filter(Boolean);
      const seo = ['nofollow', 'sponsored', 'ugc'].find(function (token) { return currentRel.includes(token); }) || '';
      panel.querySelector('[data-link-field="url"]').value = href;
      panel.querySelector('[data-link-field="title"]').value = typeof current.linkTitle === 'string' ? current.linkTitle : '';
      panel.querySelector('[data-link-field="seo"]').value = seo;
      panel.querySelector('[data-link-field="target"]').checked = target === '_blank';
      panel.querySelector('.jy-link-editor__error').textContent = '';
      panel.hidden = false;
      if (length > 0 && !selectionOverlay) {
        selectionOverlay = document.createElement('span');
        selectionOverlay.className = 'jy-link-selection-overlay';
        selectionOverlay.setAttribute('aria-hidden', 'true');
        document.body.appendChild(selectionOverlay);
      }
      positionLinkEditor();
    }

    function apply(remove) {
      if (!activeRange) return;
      const index = activeRange.index;
      const length = activeRange.length;
      if (remove) {
        if (length > 0) {
          instance.formatText(index, length, 'link', false, 'user');
          instance.formatText(index, length, 'linkTarget', false, 'user');
          instance.formatText(index, length, 'linkRel', false, 'user');
          instance.formatText(index, length, 'linkTitle', false, 'user');
        } else {
          instance.format('link', false, 'user');
          instance.format('linkTarget', false, 'user');
          instance.format('linkRel', false, 'user');
          instance.format('linkTitle', false, 'user');
        }
        close();
        return;
      }
      const url = panel.querySelector('[data-link-field="url"]').value.trim();
      if (!safeEditorLinkUrl(url)) {
        panel.querySelector('.jy-link-editor__error').textContent = strings.invalidUrl;
        return;
      }
      const title = panel.querySelector('[data-link-field="title"]').value.trim();
      const seo = panel.querySelector('[data-link-field="seo"]').value;
      const target = panel.querySelector('[data-link-field="target"]').checked ? '_blank' : false;
      const format = function (name, value) {
        if (length > 0) instance.formatText(index, length, name, value, 'user');
        else instance.format(name, value, 'user');
      };
      format('link', url);
      format('linkTarget', target);
      format('linkRel', seo || false);
      format('linkTitle', title || false);
      close();
    }

    panel = document.createElement('div');
    panel.className = 'jy-link-editor';
    panel.hidden = true;
    panel.innerHTML = '<h3 class="jy-link-editor__heading"></h3>'
      + '<div class="jy-link-editor__field"><label></label><input type="url" data-link-field="url" inputmode="url"></div>'
      + '<div class="jy-link-editor__field"><label></label><input type="text" data-link-field="title"></div>'
      + '<div class="jy-link-editor__field"><label></label><select data-link-field="seo"><option value=""></option><option value="nofollow"></option><option value="sponsored"></option><option value="ugc"></option></select></div>'
      + '<label class="jy-link-editor__check"><input type="checkbox" data-link-field="target"><span></span></label>'
      + '<p class="jy-link-editor__hint"></p><p class="jy-link-editor__error" role="alert"></p>'
      + '<div class="jy-link-editor__actions"><button type="button" class="jy-link-editor__remove"></button><button type="button" class="jy-link-editor__cancel"></button><button type="button" class="jy-link-editor__apply"></button></div>';
    document.body.appendChild(panel);
    const repositionHandler = function () { positionLinkEditor(); };
    window.addEventListener('resize', repositionHandler);
    window.addEventListener('scroll', repositionHandler, true);
    panel.querySelector('h3').textContent = strings.title;
    panel.querySelectorAll('label')[0].textContent = strings.url;
    panel.querySelectorAll('label')[1].textContent = strings.titleField;
    panel.querySelectorAll('label')[2].textContent = strings.seo;
    panel.querySelector('[data-link-field="url"]').placeholder = strings.urlPlaceholder;
    panel.querySelector('[data-link-field="target"] + span').textContent = strings.newTab;
    panel.querySelector('.jy-link-editor__hint').textContent = strings.newTabHint;
    panel.querySelector('[data-link-field="seo"] option[value=""]').textContent = strings.follow;
    panel.querySelector('[data-link-field="seo"] option[value="nofollow"]').textContent = strings.nofollow;
    panel.querySelector('[data-link-field="seo"] option[value="sponsored"]').textContent = strings.sponsored;
    panel.querySelector('[data-link-field="seo"] option[value="ugc"]').textContent = strings.ugc;
    panel.querySelector('.jy-link-editor__remove').textContent = strings.remove;
    panel.querySelector('.jy-link-editor__cancel').textContent = strings.cancel;
    panel.querySelector('.jy-link-editor__apply').textContent = strings.apply;
    panel.querySelector('.jy-link-editor__cancel').addEventListener('click', close);
    panel.querySelector('.jy-link-editor__remove').addEventListener('click', function () { apply(true); });
    panel.querySelector('.jy-link-editor__apply').addEventListener('click', function () { apply(false); });
    panel.addEventListener('mousedown', function (event) { event.stopPropagation(); });
    const toolbarContainer = toolbar.container;
    const outsideHandler = function (event) {
      if (!panel.hidden && !panel.contains(event.target)
          && !(toolbarContainer && toolbarContainer.contains(event.target))) close();
    };
    document.addEventListener('mousedown', outsideHandler);
    const selectionHandler = function (range) {
      if (range) {
        savedRange = { index: range.index, length: range.length };
        lastEditorRange = { index: range.index, length: range.length };
      }
    };
    instance.on('selection-change', selectionHandler);
    const toolbarSelectionHandler = function (event) {
      if (event.target.closest && event.target.closest('.ql-link')) {
        if (lastEditorRange) savedRange = { index: lastEditorRange.index, length: lastEditorRange.length };
        else rememberSelection();
        event.preventDefault();
        return;
      }
      rememberSelection();
    };
    toolbarContainer?.addEventListener('mousedown', toolbarSelectionHandler, true);
    toolbarContainer?.addEventListener('touchstart', toolbarSelectionHandler, { capture: true, passive: true });
    const linkClickHandler = function (event) {
      const link = event.target.closest && event.target.closest('a');
      if (!link || !instance.root.contains(link)) return;
      event.preventDefault();
      const blot = window.Quill.find(link);
      if (blot && typeof blot.offset === 'function') {
        const linkRange = {
          index: blot.offset(instance.scroll),
          length: typeof blot.length === 'function' ? blot.length() : 1
        };
        instance.setSelection(linkRange.index, linkRange.length, 'silent');
        open(linkRange);
        return;
      }
      open();
    };
    instance.root.addEventListener('click', linkClickHandler);
    toolbar.addHandler('link', function () { open(); });
    instance.__jyavaniLinkEditorPanel = panel;
    instance.__jyavaniLinkEditorCleanup = function () {
      close();
      document.removeEventListener('mousedown', outsideHandler);
      window.removeEventListener('resize', repositionHandler);
      window.removeEventListener('scroll', repositionHandler, true);
      instance.off('selection-change', selectionHandler);
      toolbarContainer?.removeEventListener('mousedown', toolbarSelectionHandler, true);
      toolbarContainer?.removeEventListener('touchstart', toolbarSelectionHandler, true);
      instance.root.removeEventListener('click', linkClickHandler);
      panel.remove();
      instance.__jyavaniLinkEditorPanel = null;
      instance.__jyavaniLinkEditorCleanup = null;
    };
    instance.__jyavaniLinkEditorInstalled = true;
  }

  function configureInstance(instance) {
    if (!instance || !instance.clipboard || instance.__jyavaniPreservedHtmlConfigured) return;
    const Delta = window.Quill.import('delta');
    instance.clipboard.addMatcher(Node.ELEMENT_NODE, function (node, delta) {
      if (!delta || !delta.ops) return delta;
      delta.ops.forEach(function (op) {
        if (!op.attributes || op.attributes['html-inline-class'] !== '') return;
        delete op.attributes['html-inline-class'];
        if (Object.keys(op.attributes).length < 1) delete op.attributes;
      });
      const classes = node.getAttribute && node.getAttribute('class');
      if (!classes || !blockClassTags.has(node.tagName.toLowerCase()) || delta.ops.length < 1) return delta;
      const length = delta.length();
      return delta.compose(new Delta().retain(Math.max(0, length - 1)).retain(1, { 'html-block-class': classes }));
    });
    instance.clipboard.addMatcher('IMG', function (node, delta) {
      const classes = node.getAttribute('class');
      if (!classes || !delta || !delta.ops) return delta;
      delta.ops.forEach(function (op) {
        op.attributes = op.attributes || {};
        delete op.attributes['html-inline-class'];
        op.attributes['html-image-class'] = classes;
      });
      return delta;
    });
    instance.clipboard.addMatcher('FIGURE', function (node, delta) {
      return isSafeProtectedRoot(node) ? new Delta().insert({ 'protected-html': node.outerHTML }) : delta;
    });
    instance.clipboard.addMatcher('DIV', function (node, delta) {
      return isSafeProtectedRoot(node) ? new Delta().insert({ 'protected-html': node.outerHTML }) : delta;
    });
    ['UL', 'OL', 'TABLE'].forEach(function (tag) {
      instance.clipboard.addMatcher(tag, function (node, delta) {
        return isSafeProtectedRoot(node) ? new Delta().insert({ 'protected-html': node.outerHTML }) : delta;
      });
    });
    Array.from(protectedBreakRootTags).forEach(function (tag) {
      instance.clipboard.addMatcher(tag.toUpperCase(), function (node, delta) {
        return isSafeProtectedRoot(node) ? new Delta().insert({ 'protected-html': node.outerHTML }) : delta;
      });
    });
    installLinkEditor(instance);
    instance.__jyavaniPreservedHtmlConfigured = true;
  }

  function getHTML(instance) {
    if (!instance || !instance.root) return '';
    normalizeEditorLinks(instance.root);
    const clone = instance.root.cloneNode(true);
    Array.from(clone.querySelectorAll('[data-jyavani-protected-html]')).forEach(function (wrapper) {
      const parent = wrapper.parentNode;
      while (wrapper.firstChild) parent.insertBefore(wrapper.firstChild, wrapper);
      parent.removeChild(wrapper);
    });
    return cleanExtraBreaks(clone.innerHTML || '');
  }

  function collapseBlankLinesInDelta(delta) {
    if (!delta || !delta.ops) return delta;
    var newOps = delta.ops.map(function(op){
      if (typeof op.insert === 'string' && op.insert.indexOf('\n\n') !== -1
          && !(op.attributes && op.attributes['table-cell'])) {
        return {insert: op.insert.replace(/\n\n+/g, '\n'), attributes: op.attributes};
      }
      return op;
    });
    return {ops: newOps};
  }

  const FULL_TOOLBAR = [
    [{ header: [1,2,3,4,5,6, false] }],
    ['bold','italic','underline','strike'],
    [{ color: [] }, { background: [] }],
    [{ script: 'sub' }, { script: 'super' }],
    [{ list: 'ordered' }, { list: 'bullet' }],
    [{ indent: '-1' }, { indent: '+1' }],
    [{ align: [] }],
    ['blockquote','code-block'],
    ['link','image','video','table'],
    [{ size: ['small', false, 'large', 'huge'] }],
    ['clean']
  ];

  function uiToast(type, title, message, duration) {
    if (window.NewNotifToast && typeof window.NewNotifToast.show === 'function') {
      window.NewNotifToast.show({
        type: type || 'info',
        title: title || null,
        message: message || '',
        duration: duration
      });
      return;
    }
    alert(message || title || 'Terjadi sesuatu.');
  }

  function isHtmlComplex(html) {
    try {
      html = stripXmlPreamble(html).trim();
      if (html === '') return false;
      const template = document.createElement('template');
      template.innerHTML = html;
      const protectedElements = new Set();
      Array.from(template.content.querySelectorAll('div')).forEach(function (element) {
        if (!isSafeProtectedRoot(element)) return;
        protectedElements.add(element);
        Array.from(element.querySelectorAll('*')).forEach(function (child) { protectedElements.add(child); });
      });
      Array.from(template.content.querySelectorAll('figure')).forEach(function (element) {
        if (protectedElements.has(element) || !isSafeProtectedRoot(element)) return;
        protectedElements.add(element);
        Array.from(element.querySelectorAll('*')).forEach(function (child) { protectedElements.add(child); });
      });
      Array.from(template.content.querySelectorAll('p,blockquote,pre,h1,h2,h3,h4,h5,h6,ul,ol,table')).forEach(function (element) {
        if (protectedElements.has(element) || !isSafeProtectedRoot(element)) return;
        protectedElements.add(element);
        Array.from(element.querySelectorAll('*')).forEach(function (child) { protectedElements.add(child); });
      });
      return Array.from(template.content.querySelectorAll('*')).some(function (element) {
        const tag = element.tagName.toLowerCase();
        if (!quillTags.has(tag)) return true;
        if (protectedElements.has(element)) return false;
        if ((tag === 'ul' || tag === 'ol' || tag === 'table' || protectedBreakRootTags.has(tag))
          && needsProtectedContainer(element)) return true;
        if (tag === 'div' || tag === 'figure' || tag === 'figcaption') return true;
        if ((tag === 'th' || tag === 'td') && !isTableCellContentSupported(element)) return true;
        if (tag === 'table') {
          const rows = Array.from(element.querySelectorAll('tr'));
          if (rows.length > TABLE_MAX_ROWS || rows.some(function (row) {
            const cells = Array.from(row.querySelectorAll(':scope > th, :scope > td'));
            return cells.length > TABLE_MAX_COLUMNS || cells.some(function (cell) {
              return tableCellNormalizedLength(cell) > TABLE_MAX_CELL_LENGTH;
            });
          })) return true;
        }
        return Array.from(element.attributes).some(function (attribute) {
          const name = attribute.name.toLowerCase();
          if (name.startsWith('on')) return true;
          if (name === 'class') return false;
          if (name === 'style') {
            if (!element.style || element.style.length < 1) return String(attribute.value || '').trim() !== '';
            return Array.from(element.style).some(function (property) { return !quillStyleProperties.has(property); });
          }
          const allowed = quillAttributes[tag];
          if (!allowed || !allowed.has(name)) return true;
          if (tag === 'a' && name === 'target' && String(attribute.value || '').toLowerCase() !== '_blank') return true;
          if (tag === 'a' && name === 'rel') {
            const rel = String(attribute.value || '').toLowerCase().split(/\s+/).filter(Boolean);
            return rel.some(function (token) { return !linkRelTokens.has(token); })
              || (String(element.getAttribute('target') || '').toLowerCase() === '_blank'
                ? (!rel.includes('noopener') || !rel.includes('noreferrer'))
                : (rel.includes('noopener') || rel.includes('noreferrer')));
          }
          if ((tag === 'th' || tag === 'td') && (name === 'colspan' || name === 'rowspan')) {
            return String(attribute.value || '1') !== '1';
          }
          return false;
        });
      });
    } catch (e) {
      return true;
    }
  }

  function isContentComplex() {
    return isHtmlComplex(canonical && canonical.value || '');
  }

  function normalizeHtmlForCompare(html) {
    html = String(html || '').trim();
    html = html.replace(/<p>\s*(?:&nbsp;|\uFEFF|<br\s*\/?>)?\s*<\/p>/gi, '');
    html = html.replace(/\s+/g, ' ').trim();
    return html;
  }

  function normalizeEditorLinks(root) {
    if (!root || typeof root.querySelectorAll !== 'function') return;
    Array.from(root.querySelectorAll('a')).forEach(function (link) {
      const target = linkTargetValue(link);
      const rel = normalizeLinkRelValue(link.getAttribute('rel'), target);
      if (rel) link.setAttribute('rel', rel);
      else link.removeAttribute('rel');
      if (target) link.setAttribute('target', target);
      else link.removeAttribute('target');
    });
  }

  function escapeXml(str) {
    return String(str || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function createRemovedMediaSvgDataUrl(opts) {
    opts = opts || {};
    const width = Math.max(320, parseInt(opts.width, 10) || 1200);
    const height = Math.max(180, parseInt(opts.height, 10) || 675);
    const title = String(opts.title || 'Media telah dihapus');
    const subtitle = String(opts.subtitle || 'dari gallery');

    const svg =
      '<svg xmlns="http://www.w3.org/2000/svg" width="' + width + '" height="' + height + '" viewBox="0 0 ' + width + ' ' + height + '" role="img" aria-label="' + title + ' ' + subtitle + '">'
      + '<defs>'
      + '<linearGradient id="bg" x1="0" y1="0" x2="1" y2="1">'
      + '<stop offset="0%" stop-color="#fff7f7"/>'
      + '<stop offset="100%" stop-color="#ffe9e9"/>'
      + '</linearGradient>'
      + '</defs>'
      + '<rect width="100%" height="100%" rx="28" fill="url(#bg)"/>'
      + '<rect x="14" y="14" width="' + (width - 28) + '" height="' + (height - 28) + '" rx="22" fill="none" stroke="#f1b5b5" stroke-width="4" stroke-dasharray="16 12"/>'
      + '<g transform="translate(' + (width / 2) + ' ' + (height / 2 - 70) + ')">'
      + '<rect x="-130" y="-82" width="260" height="164" rx="22" fill="#ffffff" stroke="#ef4444" stroke-width="10"/>'
      + '<circle cx="-42" cy="-26" r="22" fill="#fecaca"/>'
      + '<path d="M-98 42l54-54 36 36 28-28 72 72H-98z" fill="#fca5a5"/>'
      + '<path d="M-160 122L160-122" stroke="#dc2626" stroke-width="20" stroke-linecap="round"/>'
      + '</g>'
      + '<text x="50%" y="' + (height - 108) + '" text-anchor="middle" font-family="Arial, Helvetica, sans-serif" font-size="44" font-weight="700" fill="#991b1b">' + escapeXml(title) + '</text>'
      + '<text x="50%" y="' + (height - 56) + '" text-anchor="middle" font-family="Arial, Helvetica, sans-serif" font-size="30" fill="#7f1d1d">' + escapeXml(subtitle) + '</text>'
      + '</svg>';

    return 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(svg);
  }

  function buildUrlSignature(input) {
    const sig = new Set();
    const raw = String(input || '').trim();
    if (!raw) return sig;

    sig.add(raw);

    try {
      const abs = new URL(raw, window.location.origin).href;
      const urlObj = new URL(abs);

      sig.add(abs);
      sig.add(urlObj.pathname);
      sig.add(urlObj.pathname.replace(/\/+$/, '') || '/');
    } catch (e) {
      if (raw.charAt(0) === '/') {
        sig.add(raw.replace(/\/+$/, '') || '/');
      }
    }

    return sig;
  }

  function hasSignatureMatch(a, b) {
    if (!(a instanceof Set) || !(b instanceof Set) || a.size < 1 || b.size < 1) {
      return false;
    }
    for (const v of a) {
      if (b.has(v)) return true;
    }
    return false;
  }

  function getMediaSelector() {
    if (typeof window.openMediaSelector === 'function') return window.openMediaSelector;
    if (window.ADIWIRA && window.ADIWIRA.media && typeof window.ADIWIRA.media.openMediaSelector === 'function') {
      return window.ADIWIRA.media.openMediaSelector;
    }
    return null;
  }

  function getFileSelector() {
    if (typeof window.openFileSelector === 'function') return window.openFileSelector;
    if (window.ADIWIRA && window.ADIWIRA.file && typeof window.ADIWIRA.file.openFileSelector === 'function') {
      return window.ADIWIRA.file.openFileSelector;
    }
    return null;
  }

  function normalizeMedia(detail) {
    if (typeof window.normalizeMedia === 'function') return window.normalizeMedia(detail);
    if (!detail) return null;

    const m = detail.media && typeof detail.media === 'object' ? detail.media : detail;
    return {
      id: (m.id != null) ? (parseInt(m.id, 10) || null) : null,
      url: (m.url != null) ? String(m.url || '') : '',
      title: (m.title != null) ? String(m.title || '') : '',
      alt: (m.alt != null) ? String(m.alt || '') : '',
      caption: (m.caption != null) ? String(m.caption || '') : '',
      credit: (m.credit != null) ? String(m.credit || '') : '',
      extensions: (m.extensions && typeof m.extensions === 'object' && !Array.isArray(m.extensions)) ? m.extensions : {}
    };
  }

  function applyEditorImageDisplay(img) {
    // no-op: display is handled by CSS (.adam-quill .ql-editor img)
  }

  function normalizeEditorImages(rootEl) {
    if (!rootEl) return;
    const imgs = Array.from(rootEl.querySelectorAll('img'));
    imgs.forEach(function(img){
      applyEditorImageDisplay(img);
    });
  }

  function applyAttributesToInsertedImage(m) {
    try {
      if (!m || !m.url) return;
      const editorEl = document.getElementById('quill-editor');
      if (!editorEl) return;

      const imgs = Array.from(editorEl.querySelectorAll('img')).filter(function(i){
        try {
          return i.getAttribute && (i.getAttribute('src') === m.url);
        } catch (e) {
          return false;
        }
      });

      if (!imgs.length) {
        const srcEnds = m.url.split('/').slice(-1)[0];
        const altc = Array.from(editorEl.querySelectorAll('img')).filter(function(i){
          try {
            return i.getAttribute
              && String(i.getAttribute('src') || '').endsWith(srcEnds);
          } catch (e) {
            return false;
          }
        });
        if (altc.length) imgs.push.apply(imgs, altc);
      }

      let target = null;
      if (imgs.length) target = imgs[imgs.length - 1];
      if (!target) return;

      const alt = m.alt && String(m.alt).trim() !== '' ? m.alt : m.title;
      if (alt) target.setAttribute('alt', alt);
      if (m.title) target.setAttribute('title', m.title);
      if (m.caption) target.setAttribute('data-caption', m.caption);
      applyEditorImageDisplay(target);
    } catch (e) {
      console.warn('[quill] applyAttributesToInsertedImage error', e);
    }
  }

  function applyRemovedPlaceholderToImage(img, mediaId) {
    if (!img) return;

    const removedSrc = createRemovedMediaSvgDataUrl({
      width: 1200,
      height: 675,
      title: 'Media telah dihapus',
      subtitle: 'dari gallery'
    });

    img.setAttribute('src', removedSrc);
    img.setAttribute('alt', 'Media was deleted from the gallery');
    img.setAttribute('title', 'Media telah dihapus dari gallery');
    img.setAttribute('data-media-removed', '1');

    img.removeAttribute('data-caption');
    img.removeAttribute('srcset');

    img.style.background = '#fff7f7';
    img.style.border = '1px solid #f1b5b5';
    img.style.borderRadius = '8px';

    applyEditorImageDisplay(img);

    const figure = img.closest && img.closest('figure');
    if (figure) {
      const cap = figure.querySelector('figcaption');
      if (cap) {
        cap.textContent = 'Media was deleted from the gallery';
      }
    }
  }

  function handleDeletedMedia(detail) {
    if (!detail || !quill || !quill.root) return;

    const deletedUrlSig = new Set();

    const rawUrls = [];
    if (detail.url) rawUrls.push(detail.url);
    if (Array.isArray(detail.deleted_urls)) rawUrls.push.apply(rawUrls, detail.deleted_urls);

    rawUrls.forEach(function(u){
      const sig = buildUrlSignature(u);
      sig.forEach(function(v){ deletedUrlSig.add(v); });
    });

    if (deletedUrlSig.size < 1) return;

    const editorEl = document.getElementById('quill-editor');
    if (!editorEl) return;

    const imgs = Array.from(editorEl.querySelectorAll('img'));
    let changed = false;

    imgs.forEach(function(img){
      if (img.getAttribute('data-media-removed') === '1') return;

      const srcRaw = String(img.getAttribute('src') || img.src || '').trim();
      const sig = buildUrlSignature(srcRaw);

      const matchByUrl = hasSignatureMatch(sig, deletedUrlSig);

      if (!matchByUrl) return;

      changed = true;
      applyRemovedPlaceholderToImage(img, '');
    });

    if (changed) {
      normalizeEditorImages(editorEl);

      try {
        quill.update('api');
      } catch (e) {}

      if (canonical) {
        canonical.value = getHTML(quill);
      }

      uiToast(
        'warning',
        'Editor',
        'Image removed from gallery changed to placeholder in the editor.',
        3200
      );
    }
  }

  function attachToolbarHandlers(localQuill) {
    try {
      const tb = localQuill.getModule && localQuill.getModule('toolbar');
      if (!tb || typeof tb.addHandler !== 'function') return;

      tb.addHandler('image', function() {
        var savedRange = window.__quillRange || localQuill.getSelection() || {
          index: localQuill.getLength(),
          length: 0
        };
        window.__quillRange = null;
        if (localQuill && localQuill.root) localQuill.root.blur();
        const selector = getMediaSelector();

        if (!selector) {
          const url = prompt('Masukkan URL gambar:');
          if (url) {
            localQuill.insertEmbed(savedRange.index, 'image', url, 'user');

            setTimeout(function(){
              applyAttributesToInsertedImage({ url: url });
              normalizeEditorImages(document.getElementById('quill-editor'));
            }, 40);

            localQuill.setSelection(savedRange.index + 1, 0);
          }
          return;
        }

        const form = localQuill.root.closest('form');
        // Focusing the picker can change Quill's internal wrappers (e.g. an
        // empty style attribute on a protected figure) without editing the draft.
        const editor = window.JyavaniEditor?.current?.();
        const revision = editor?.getRevision();
        const original = getHTML(localQuill);
        selector({ url: ADMIN_PATH + '/admin/modal_img/index.php?embedded=1', form,
          context: { surface: 'admin.content.editor', field: 'content',
            consumer: form?.getAttribute('id')?.includes('page') ? 'page' : 'post',
            resource_id: form?.querySelector('input[name="id"]')?.value || null } })
          .then(function(detail){
            if (!detail || !localQuill.root.isConnected) return;
            if ((editor && (editor.getMode() !== 'quill' || editor.getRevision() !== revision))
                || original !== getHTML(localQuill)) {
              window.NewNotifToast?.show({ type: 'warning', message: window.jyavaniEditorI18n?.imageConflict });
              return;
            }
            const m = normalizeMedia(detail);
            if (!m || !m.url) return;

            const alt = m.alt && String(m.alt).trim() !== '' ? String(m.alt) : String(m.title || '');
            const imageHtml = '<img src="' + escapeXml(m.url) + '"'
              + (m.placement ? ' alt="' + escapeXml(m.alt) + '"' : (alt ? ' alt="' + escapeXml(alt) + '"' : ''))
              + (Number(m.id) > 0 ? ' data-media-id="' + Number(m.id) + '"' : '')
              + (m.placement?.key ? ' data-media-usage="' + escapeXml(m.placement.key) + '"' : '')
              + (Number.isInteger(m.placement?.overrides) ? ' data-media-overrides="' + m.placement.overrides + '"' : '')
              + (m.placement?.slug ? ' data-media-slug="' + escapeXml(m.placement.slug) + '"' : '')
              + (m.title ? ' title="' + escapeXml(m.title) + '"' : '')
              + (m.caption ? ' data-caption="' + escapeXml(m.caption) + '"' : '')
              + '>';
            const html = m.caption
              ? '<figure>' + imageHtml + '<figcaption>' + escapeXml(m.caption) + '</figcaption></figure>'
              : imageHtml;
            const beforeLength = localQuill.getLength();
            localQuill.clipboard.dangerouslyPasteHTML(savedRange.index, html, 'user');

            normalizeEditorImages(localQuill.root);

            localQuill.setSelection(savedRange.index + Math.max(1, localQuill.getLength() - beforeLength), 0);
          })
          .catch(function(err){
            console.warn('[quill:image handler] selector error', err);
          });
      });

      tb.addHandler('video', function () {
        var savedRange = window.__quillRange || localQuill.getSelection() || {
          index: localQuill.getLength() - 1,
          length: 0
        };
        window.__quillRange = null;
        if (localQuill && localQuill.root) localQuill.root.blur();

        const pickFile = getFileSelector();
        if (!pickFile) {
          alert('File selector not loaded. Make sure file-selector.js is included in edit.php');
          return;
        }

        pickFile({
          url: ADMIN_PATH + '/admin/modal_file/index.php?embedded=1',
          maxWidth: '980px'
        }).then(function (picked) {
          const f = (typeof window.normalizeFile === 'function') ? window.normalizeFile(picked) : picked;
          if (!f) return;

          const htmlToInsert = (typeof window.generateFileShortcode === 'function')
            ? window.generateFileShortcode(f)
            : '';

          if (!htmlToInsert) return;

          localQuill.clipboard.dangerouslyPasteHTML(savedRange.index, htmlToInsert);
          localQuill.setSelection(savedRange.index + 2, 0);
        }).catch(function (err) {
          console.warn('[file selector] error', err);
        });
      });

      console.debug('[quill] toolbar handlers attached');
    } catch (e) {
      console.warn('[quill] attachToolbarHandlers failed', e);
    }
  }

  function initQuill() {
    if (quill) return;

    if (isContentComplex()) {
      window.ADIWIRA.quillDisabled = true;
      const qRadio = document.getElementById('editor-quill');
      if (qRadio) {
        qRadio.setAttribute('data-quill-disabled', '1');
        qRadio.title = 'Konten mengandung blok kompleks — klik untuk tindakan (Hapus kode lama atau Batalkan).';
      }
      console.info('[quill] init skipped (complex content).');
      return;
    }

    if (typeof window.Quill !== 'function') {
      console.warn('[quill] Quill not loaded');
      return;
    }

    const editorEl = document.getElementById('quill-editor');
    const toolbarEl = document.getElementById('quill-toolbar');
    if (!editorEl) {
      console.warn('[quill] #quill-editor missing');
      return;
    }

    let toolbarOption = FULL_TOOLBAR;
    try {
      if (toolbarEl && toolbarEl.innerHTML && toolbarEl.innerHTML.trim().length > 8) {
        toolbarOption = '#quill-toolbar';
      }
    } catch (e) {
      toolbarOption = FULL_TOOLBAR;
    }

    editorEl.innerHTML = '';

    quill = new Quill(editorEl, {
      theme: 'snow',
      bounds: '#quill-area',
      modules: { toolbar: toolbarOption },
      placeholder: window.QUILL_PLACEHOLDER || 'Write article content here...'
    });

    if (window.JyavaniQuillTable) window.JyavaniQuillTable.configure(quill);
    configureInstance(quill);

    attachToolbarHandlers(quill);

    (function(){
      var tb = document.querySelector('.ql-toolbar');
      if (tb) {
        tb.addEventListener('touchstart', function(e){
          if (e.target.closest('.ql-picker')) return;
          if (e.target.closest('button') && quill && quill.root && document.activeElement === quill.root) {
            window.__quillRange = quill.getSelection();
            quill.root.blur();
          }
        }, { passive: true });
      }
    })();

    if (!window.ADIWIRA.__editQuillMediaDeletedBound) {
      window.ADIWIRA.__editQuillMediaDeletedBound = true;

      document.addEventListener('media:deleted', function(e){
        handleDeletedMedia(e && e.detail ? e.detail : null);
      });

      window.addEventListener('media:deleted', function(e){
        handleDeletedMedia(e && e.detail ? e.detail : null);
      });

      window.addEventListener('message', function(ev){
        try {
          if (!ev.data || ev.data.type !== 'media:deleted') return;
          handleDeletedMedia(ev.data.detail || null);
        } catch (err) {
          console.error('[quill] media:deleted message error', err);
        }
      });
    }

    window.__adiwira_quill_for_preview = quill;

    suppress = true;
    try {
      const initial = canonical ? (canonical.value || '') : '';
      const cleaned = cleanExtraBreaks(initial || '');
      const delta = collapseBlankLinesInDelta(quill.clipboard.convert(cleaned));
      quill.setContents(delta, 'silent');
      normalizeEditorLinks(quill.root);
      restoreImageDataAttributes(initial);
      if (canonical) canonical.value = cleaned;
    } catch (e) {
      try {
        const fallback = canonical ? (canonical.value || '') : '';
        const cleanedFallback = cleanExtraBreaks(fallback || '');
        const delta = collapseBlankLinesInDelta(quill.clipboard.convert(cleanedFallback));
        quill.setContents(delta, 'silent');
        normalizeEditorLinks(quill.root);
        restoreImageDataAttributes(canonical ? canonical.value : '');
        if (canonical) canonical.value = cleanedFallback;
      } catch (_) {}
    }

    setTimeout(function(){
      suppress = false;
      normalizeEditorImages(editorEl);
    }, 60);

    quill.on('text-change', function() {
      if (suppress) return;
      try {
        normalizeEditorLinks(quill.root);
        if (canonical) canonical.value = getHTML(quill);
      } catch (e) {}
    });

    console.debug(
      '[quill] initialized (toolbarOption=',
      (toolbarOption === '#quill-toolbar' ? '#quill-toolbar' : 'FULL_TOOLBAR'),
      ')'
    );
  }

  function setHTMLIfDifferent(html) {
    if (!quill) return;
    html = html || '';

    try {
      const cur = getHTML(quill);
      if (normalizeHtmlForCompare(cur) === normalizeHtmlForCompare(html)) return;

      suppress = true;
      const cleaned = cleanExtraBreaks(html || '');
      const delta = collapseBlankLinesInDelta(quill.clipboard.convert(cleaned));
      quill.setContents(delta, 'silent');
      normalizeEditorLinks(quill.root);
      restoreImageDataAttributes(html);

      if (canonical) canonical.value = cleaned;

      setTimeout(function(){
        suppress = false;
        normalizeEditorImages(document.getElementById('quill-editor'));
      }, 40);
    } catch (e) {
      try {
        const cleaned = cleanExtraBreaks(html || '');
        const delta = collapseBlankLinesInDelta(quill.clipboard.convert(cleaned));
        quill.setContents(delta, 'silent');
        normalizeEditorLinks(quill.root);
        restoreImageDataAttributes(html);
        if (canonical) canonical.value = cleaned;
        normalizeEditorImages(document.getElementById('quill-editor'));
      } catch (_) {}
    }
  }

  function restoreImageDataAttributes(originalHtml) {
    if (!originalHtml || !quill || !quill.root) return;
    try {
      var div = document.createElement('div');
      div.innerHTML = originalHtml;
      var originals = div.querySelectorAll('img');
      if (!originals.length) return;

      var attrMap = new Map();
      Array.from(originals).forEach(function(img){
        var src = img.getAttribute('src');
        if (!src) return;
        if (!attrMap.has(src)) attrMap.set(src, []);
        attrMap.get(src).push(img);
      });

      if (!attrMap.size) return;

      Array.from(quill.root.querySelectorAll('img')).forEach(function(img){
        var src = img.getAttribute('src');
        if (!src) return;
        var source = attrMap.get(src)?.shift();
        if (!source) return;
        quillAttributes.img.forEach(function(attr){
          if (attr !== 'src' && source.hasAttribute(attr)) img.setAttribute(attr, source.getAttribute(attr));
        });
      });
    } catch(e) {
      console.warn('[quill] restoreImageDataAttributes', e);
    }
  }

  function stripComplexBlocksAndReturn(html) {
    html = String(html || '');
    html = html.replace(/<\?[\s\S]*?\?>/g, '');
    const template = document.createElement('template');
    template.innerHTML = html;
    const destructiveTags = new Set(['script', 'style', 'iframe', 'embed', 'object', 'form', 'svg', 'canvas', 'link', 'meta']);
    const protectedElements = new Set();
    Array.from(template.content.querySelectorAll('div,figure,p,blockquote,pre,h1,h2,h3,h4,h5,h6,ul,ol,table')).forEach(function (element) {
      if (protectedElements.has(element) || !isSafeProtectedRoot(element)) return;
      protectedElements.add(element);
      Array.from(element.querySelectorAll('*')).forEach(function (child) { protectedElements.add(child); });
    });

    Array.from(template.content.querySelectorAll('*')).reverse().forEach(function (element) {
      const tag = element.tagName.toLowerCase();
      if (destructiveTags.has(tag)) {
        element.remove();
        return;
      }
      if (protectedElements.has(element)) return;
      if (!quillTags.has(tag) || tag === 'div' || tag === 'figure' || tag === 'figcaption') {
        const parent = element.parentNode;
        if (!parent) return;
        while (element.firstChild) parent.insertBefore(element.firstChild, element);
        element.remove();
        return;
      }
      if ((tag === 'th' || tag === 'td') && !isTableCellContentSupported(element)) {
        element.textContent = tableCellPlainText(element);
      }
      Array.from(element.attributes).forEach(function (attribute) {
        const name = attribute.name.toLowerCase();
        if (name === 'class') return;
        if (name === 'style') {
          element.removeAttribute(attribute.name);
          return;
        }
        const allowed = quillAttributes[tag];
        if (name.startsWith('on') || !allowed || !allowed.has(name)
            || (tag === 'a' && name === 'target' && String(attribute.value || '').toLowerCase() !== '_blank')
            || ((tag === 'th' || tag === 'td') && (name === 'colspan' || name === 'rowspan') && String(attribute.value || '1') !== '1')) {
          element.removeAttribute(attribute.name);
        }
      });
    });

    const stripped = template.innerHTML;
    return isHtmlComplex(stripped) ? escapeXml(template.content.textContent || '') : stripped;
  }

  function forceEnableQuillAfterStrip() {
    if (!canonical) return false;

    try {
      const original = canonical.value || '';
      const stripped = stripComplexBlocksAndReturn(original);

      if (window.ADIWIRA && window.ADIWIRA.editor) {
        window.ADIWIRA.editor._programmatic = true;
      }

      canonical.value = stripped;

      try {
        const cmApi = window.ADIWIRA.codemirror;
        const cm = cmApi && cmApi.getInstance && cmApi.getInstance();

        if (cm && typeof cmApi.setValueSilent === 'function') {
          cmApi.setValueSilent(stripped);
        } else if (cm && typeof cm.setValue === 'function') {
          cm.setValue(stripped);
          try {
            if (typeof cm.refresh === 'function') cm.refresh();
          } catch (e) {}
        }
      } catch (e) {
        console.warn('[quill] update CM failed', e);
      }

      const qRadio = document.getElementById('editor-quill');
      initQuill();
      if (!quill) {
        window.ADIWIRA.editor._programmatic = false;
        return false;
      }

      window.ADIWIRA.quillDisabled = false;
      if (qRadio) {
        qRadio.removeAttribute('data-quill-disabled');
        qRadio.title = '';
      }

      try {
        if (qRadio) qRadio.checked = true;

        const cmRadio = document.getElementById('editor-codemirror');
        if (cmRadio) cmRadio.checked = false;

        if (window.ADIWIRA.editor && typeof window.ADIWIRA.editor.applyEditorMode === 'function') {
          window.ADIWIRA.editor.applyEditorMode();
        }
        setTimeout(function(){
          if (window.ADIWIRA && window.ADIWIRA.editor) {
            window.ADIWIRA.editor._programmatic = false;
          }
        }, 120);
      } catch (e) {
        console.warn('[quill] post-strip UI switch failed', e);
      }
      return true;
    } catch (e) {
      if (window.ADIWIRA && window.ADIWIRA.editor) {
        window.ADIWIRA.editor._programmatic = false;
      }
      console.error('[quill] forceEnableQuillAfterStrip error', e);
      return false;
    }
  }

  registerPreservedHtmlFormats();
  registerSeoLinkFormat();

  window.ADIWIRA.quill = {
    initQuill,
    isContentComplex,
    isHtmlComplex,
    cleanExtraBreaks,
    configureInstance,
    getHTML,
    normalizeEditorLinks,
    stripComplexHtml: stripComplexBlocksAndReturn,
    toolbarConfig: function(){ return JSON.parse(JSON.stringify(FULL_TOOLBAR)); },
    forceEnableQuillAfterStrip,
    setHTMLIfDifferent,
    getInstance: function(){ return quill; }
  };
})();
