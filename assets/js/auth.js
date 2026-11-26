// "Show password" checkbox: reveals every password field in the same form
document.querySelectorAll('[data-show-password]').forEach((checkbox) => {
  const form = checkbox.closest('form')
  if (!form) return
  const apply = () => {
    form.querySelectorAll('[data-password-input]').forEach((input) => {
      input.type = checkbox.checked ? 'text' : 'password'
    })
  }
  checkbox.addEventListener('change', apply)
  apply()
})

// Prevents double submission: after a valid submit, the button is disabled and shows "Please wait…".
document.querySelectorAll('form[data-single-submit]').forEach((form) => {
  form.addEventListener('submit', () => {
    if (!form.reportValidity()) return
    const submit = form.querySelector('button[type="submit"]')
    if (submit) {
      submit.disabled = true
      submit.setAttribute('aria-busy', 'true')
      submit.textContent = 'Please wait…'
    }
  })
})

// Code boxes accept digits only and at most 6 characters.
document.querySelectorAll('.code-input').forEach((input) => {
  input.addEventListener('input', () => {
    input.value = input.value.replace(/\D/g, '').slice(0, 6)
  })
})
