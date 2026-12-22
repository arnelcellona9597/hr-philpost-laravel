// The contract issue grid: tick the workers, adjust anyone who differs, and send the whole list as one
// JSON field, because a long list has more inputs than PHP's max_input_vars lets through.
const form = document.getElementById('contract-grid')
const rows = [...form.querySelectorAll('tr[data-row]')]
const all = document.getElementById('select-all')
const count = document.getElementById('selected-count')

const refresh = () => {
  const selected = rows.filter((row) => row.querySelector('[data-selected]').checked).length
  count.textContent = selected
  all.checked = selected === rows.length
}

all.addEventListener('change', () => {
  rows.forEach((row) => { row.querySelector('[data-selected]').checked = all.checked })
  refresh()
})
form.addEventListener('change', (event) => {
  if (event.target.matches('[data-selected]')) refresh()
})

// A scope brings the office and supervisor that go with it, when it has them.
const applyScope = (row, option) => {
  if (option?.dataset.office) row.querySelector('[data-field=office]').value = option.dataset.office
  if (option?.dataset.place) row.querySelector('[data-field=place_of_service]').value = option.dataset.place
}

form.addEventListener('change', (event) => {
  if (event.target.matches('[data-field=scope]')) {
    applyScope(event.target.closest('tr'), event.target.selectedOptions[0])
  } else if (event.target.id === 'scope') {
    rows.forEach((row) => {
      const select = row.querySelector('[data-field=scope]')
      if (!select.value) {
        select.value = event.target.value
        applyScope(row, event.target.selectedOptions[0])
      }
    })
  }
})

// Choosing a wage region fills in that region's minimum daily wage and its wage order; typing a wage by
// hand makes it the worker's own rate.
form.addEventListener('change', (event) => {
  const row = event.target.closest('tr[data-row]')
  if (!row) return

  if (event.target.matches('[data-wage-region]')) {
    const option = event.target.selectedOptions[0]
    if (!option?.dataset.rate) return
    row.querySelector('[data-field=daily_wage]').value = option.dataset.rate
    row.querySelector('[data-field=wage_order]').value = option.dataset.order ?? ''
    row.querySelector('[data-field=second_wage]').value = option.dataset.second ?? ''
    row.querySelector('[data-field=second_wage_from]').value = option.dataset.secondFrom ?? ''
    const source = row.querySelector('[data-wage-source]')
    source.textContent = 'Regional minimum' + (option.dataset.order ? ' · ' + option.dataset.order : '') + (option.dataset.secondLabel ?? '')
    source.classList.remove('text-danger')
    source.classList.add('text-muted')
  } else if (event.target.matches('[data-field=daily_wage]')) {
    const region = row.querySelector('[data-wage-region]')
    if (region.selectedOptions[0]?.dataset.rate !== event.target.value) {
      region.value = ''
      row.querySelector('[data-field=wage_order]').value = ''
      row.querySelector('[data-field=second_wage]').value = ''
      row.querySelector('[data-field=second_wage_from]').value = ''
      row.querySelector('[data-wage-source]').textContent = 'Typed'
    }
  }
})

form.addEventListener('submit', () => {
  const list = rows.map((row) => ({
    selected: row.querySelector('[data-selected]').checked,
    employee: Number(row.dataset.employee),
    ...Object.fromEntries([...row.querySelectorAll('[data-field]')].map((input) => [input.dataset.field, input.value])),
  }))
  document.getElementById('grid-input').value = JSON.stringify(list)
})
