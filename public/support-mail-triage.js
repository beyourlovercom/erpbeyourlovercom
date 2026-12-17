'use strict';
document.querySelectorAll('details[data-message]').forEach(panel => {
  const feedback = panel.querySelector('[data-feedback]');
  const results = panel.querySelector('[data-results]');
  const search = panel.querySelector('input');
  const kind = panel.querySelector('select');
  let revision = 0;
  let busy = false;
  async function call(op, input = {}) {
    if (busy) return;
    busy = true;
    try {
      const target = kind.value;
      const response = await fetch('/exmail/support-triage/' + panel.dataset.message + '/' + target, {
        method: 'POST',
        headers: {'Content-Type': 'application/json', Accept: 'application/json',
          'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content},
        body: JSON.stringify({op, revision, ...input})
      });
      if (!response.ok) throw new Error(response.status === 409 ? '关联已变更，请点「已关联」刷新。' : response.status === 503 && target === 'tickets' ? '订单与工单的关联尚未启用。' : '操作未完成，请检查权限或输入。');
      const data = await response.json();
      revision = data.revision;
      feedback.textContent = ['add', 'remove'].includes(op) ? '已保存。' : op === 'search' && !data[target].length ? '未找到已匹配的记录。' : '';
      results.replaceChildren();
      data[target].forEach(order => {
        const li = document.createElement('li');
        li.textContent = order.number + ' · ' + (order.customer || '') + ' ';
        const button = document.createElement('button');
        const action = op === 'search' ? 'add' : 'remove';
        button.textContent = action === 'add' ? '确认关联' : '撤回';
        button.addEventListener('click', () => { if (kind.value === target) call(action, {ids: [order.id], ...(action === 'add' && target === 'tickets' ? {query: input.query} : {})}); });
        li.append(button);
        results.append(li);
      });
    } catch (error) {
      feedback.textContent = error.message;
    } finally {
      busy = false;
    }
  }
  kind.onchange = () => {
    search.value = '';
    search.placeholder = kind.value === 'tickets' ? '请输入完整订单号' : '订单编号或客户姓名';
    results.replaceChildren();
    feedback.textContent = '';
  };
  panel.querySelector('[data-op=search]').onclick = () => call('search', {query: search.value.trim()});
  panel.querySelector('[data-op=list]').onclick = () => call('list');
});
