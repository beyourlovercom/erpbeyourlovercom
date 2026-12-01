import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import PermissionMatrix from './PermissionMatrix.vue'

const catalog = {
  通用: { label: '通用', permissions: [{ key: 'dashboard.view', label: '查看仪表盘' }] },
  系统: { label: '系统', permissions: [{ key: 'system.permissions.manage', label: '管理系统权限' }] },
}

describe('PermissionMatrix', () => {
  it('shows module-inherited rights without persisting redundant standalone grants', async () => {
    const wrapper = mount(PermissionMatrix, { props: { modelValue: ['module.orders'], catalog: { 模块: { label: '模块', permissions: [{ key: 'module.orders', label: '订单完整授权', inherits: ['orders.import'] }] }, 订单: { label: '订单', permissions: [{ key: 'orders.import', label: '导入订单' }] } } } })
    const boxes = wrapper.findAll('input[type="checkbox"]')
    expect((boxes[1].element as HTMLInputElement).checked).toBe(true)
    expect((boxes[1].element as HTMLInputElement).disabled).toBe(true)
    await boxes[0].trigger('change')
    expect(wrapper.emitted('update:modelValue')?.[0]?.[0]).toEqual([])
    expect((boxes[1].element as HTMLInputElement).checked).toBe(false)
  })

  it('renders Chinese group labels', () => {
    const wrapper = mount(PermissionMatrix, {
      props: { modelValue: [], catalog, disabled: false },
    })
    expect(wrapper.text()).toContain('通用')
    expect(wrapper.text()).toContain('系统')
  })

  it('renders Chinese permission labels', () => {
    const wrapper = mount(PermissionMatrix, {
      props: { modelValue: [], catalog, disabled: false },
    })
    expect(wrapper.text()).toContain('查看仪表盘')
    expect(wrapper.text()).toContain('管理系统权限')
  })

  it('aligns Chinese name, English permission key, and checkbox in one labeled row', () => {
    const wrapper = mount(PermissionMatrix, {
      props: { modelValue: ['dashboard.view'], catalog, disabled: false },
    })
    const rows = wrapper.findAll('label.permission-item')
    expect(rows).toHaveLength(2)
    expect(rows[0].find('.permission-item-cn').text()).toBe('查看仪表盘')
    expect(rows[0].find('.permission-item-key').text()).toBe('dashboard.view')
    expect(rows[0].find('input.permission-item-check[type=checkbox]').exists()).toBe(true)
    expect(wrapper.find('.permission-matrix-column-head').text()).toContain('英文权限键')
    expect(wrapper.find('.permission-matrix-column-head').text()).toContain('中文名称')
    expect(wrapper.findAll('.permission-group-heading')).toHaveLength(2)
    expect(wrapper.find('.permission-matrix-count').text()).toContain('已选择 1 / 2 项权限')
  })

  it('clear-all removes prior role keys and preserves only explicitly reselected keys', async () => {
    const wrapper = mount(PermissionMatrix, {
      props: { modelValue: ['dashboard.view', 'system.permissions.manage'], catalog, disabled: false },
    })
    await wrapper.findAll('button').find(b => b.text() === '取消全选')!.trigger('click')
    expect(wrapper.emitted('update:modelValue')![0][0]).toEqual([])
    await wrapper.setProps({ modelValue: [] })
    expect(wrapper.find('.permission-matrix-count').text()).toContain('已选择 0 / 2 项权限')
    await wrapper.findAll('.permission-item')[0].find('input[type=checkbox]').trigger('change')
    const updates = wrapper.emitted('update:modelValue')!
    expect(updates[updates.length - 1][0]).toEqual(['dashboard.view'])
  })

  it('shows checked state for modelValue keys', () => {
    const wrapper = mount(PermissionMatrix, {
      props: { modelValue: ['dashboard.view'], catalog, disabled: false },
    })
    const checkboxes = wrapper.findAll('input[type="checkbox"]')
    expect((checkboxes[0].element as HTMLInputElement).checked).toBe(true)
    expect((checkboxes[1].element as HTMLInputElement).checked).toBe(false)
  })

  it('emits update:modelValue on checkbox toggle', async () => {
    const wrapper = mount(PermissionMatrix, {
      props: { modelValue: [], catalog, disabled: false },
    })
    await wrapper.find('input[type="checkbox"]').trigger('change')
    const emitted = wrapper.emitted('update:modelValue')
    expect(emitted).toBeTruthy()
    expect(emitted![0][0]).toContain('dashboard.view')
  })

  it('全选 button selects all permissions', async () => {
    const wrapper = mount(PermissionMatrix, {
      props: { modelValue: [], catalog, disabled: false },
    })
    await wrapper.find('button').trigger('click')
    const emitted = wrapper.emitted('update:modelValue')
    expect(emitted).toBeTruthy()
    const val = emitted![0][0] as string[]
    expect(val).toContain('dashboard.view')
    expect(val).toContain('system.permissions.manage')
  })

  it('取消全选 button clears all permissions', async () => {
    const wrapper = mount(PermissionMatrix, {
      props: { modelValue: ['dashboard.view', 'system.permissions.manage'], catalog, disabled: false },
    })
    const buttons = wrapper.findAll('button')
    const clearBtn = buttons.find((b) => b.text() === '取消全选')
    expect(clearBtn).toBeTruthy()
    await clearBtn!.trigger('click')
    const emitted = wrapper.emitted('update:modelValue')
    expect(emitted).toBeTruthy()
    expect(emitted![0][0]).toEqual([])
  })

  it('disables checkboxes and hides action buttons in disabled mode', () => {
    const wrapper = mount(PermissionMatrix, {
      props: { modelValue: [], catalog, disabled: true },
    })
    const checkboxes = wrapper.findAll('input[type="checkbox"]')
    checkboxes.forEach((cb) => expect((cb.element as HTMLInputElement).disabled).toBe(true))
    expect(wrapper.find('.permission-matrix-actions').exists()).toBe(false)
  })

  it('does not emit on toggle when disabled', async () => {
    const wrapper = mount(PermissionMatrix, {
      props: { modelValue: [], catalog, disabled: true },
    })
    await wrapper.find('input[type="checkbox"]').trigger('change')
    expect(wrapper.emitted('update:modelValue')).toBeFalsy()
  })
})
