/*
 * This file is part of EC-CUBE
 *
 * Copyright(c) EC-CUBE CO.,LTD. All Rights Reserved.
 *
 * http://www.ec-cube.co.jp/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
*/

/**
 * セクション (#position_*) 内のブロックの hidden input (配置先・並び順) を DOM の順序に合わせる.
 * layout.twig のコンテキストメニューからも window.updateUpDown として呼ばれる.
 */
var updateUpDown = function(sortable) {
    // プラグインが jQuery オブジェクトを渡す呼び出し (window.updateUpDown($('#position_3'))) も受け付ける
    if (window.jQuery && sortable instanceof window.jQuery) {
        sortable = sortable.get(0);
    }
    var blocks = Array.from(sortable.children).filter(function(el) {
        return el.tagName === 'DIV' && !el.classList.contains('sortable-chosen');
    });

    blocks.forEach(function(block) {
        block.classList.remove('first');
        var targetId = block.querySelector('input.target-id');
        if (targetId) targetId.value = sortable.id.replace('position_', '');
    });

    if (blocks.length > 0) {
        blocks[0].classList.add('first');
    }

    sortable.querySelectorAll('input.block-row').forEach(function(input, i) {
        input.value = i;
    });
};
window.updateUpDown = updateUpDown;

// ブロックが無いセクションには「ドラッグ&ドロップしてください」の案内を表示する
var togglePlaceholder = function(sortable) {
    var placeholders = sortable.querySelectorAll(':scope > .target-placeholder');
    if (sortable.querySelectorAll(':scope > .block').length > 0) {
        placeholders.forEach(function(ph) { ph.remove(); });
    } else if (placeholders.length === 0) {
        var tpl = document.getElementById('target-placeholder');
        if (tpl) sortable.insertAdjacentHTML('beforeend', tpl.innerHTML);
    }
};

document.addEventListener('DOMContentLoaded', function() {
    // `window.els` is defined in layout.twig (array of CSS selectors like ['#position_1', ...])
    if (!window.els || !window.els.length) return;

    var containers = Array.from(document.querySelectorAll(window.els.join(',')));

    containers.forEach(function(el) {
        updateUpDown(el);
    });

    containers.forEach(function(container) {
        Sortable.create(container, {
            // 同じ group のセクション間でブロックを移動できる
            group: 'layout-blocks',
            draggable: '.block',
            animation: 150,
            onEnd: function(evt) {
                togglePlaceholder(evt.from);
                togglePlaceholder(evt.to);
                updateUpDown(evt.to);
                if (evt.from !== evt.to) {
                    updateUpDown(evt.from);
                }
            }
        });
    });
});
