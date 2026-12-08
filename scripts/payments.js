function toggleDebited(button) {
  const debited = button.getAttribute("aria-pressed") !== "true";
  button.disabled = true;

  fetch("endpoints/subscription/set_debited.php", {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-CSRF-Token": window.csrfToken,
    },
    body: JSON.stringify({
      id: Number(button.dataset.id),
      date: button.dataset.date,
      debited: debited,
    }),
  })
    .then((response) => {
      if (!response.ok) {
        throw new Error(translate("network_response_error"));
      }
      return response.json();
    })
    .then((data) => {
      if (!data.success) {
        throw new Error(data.message || translate("error"));
      }
      button.setAttribute("aria-pressed", String(debited));
      button.closest(".payment-row").classList.toggle("debited", debited);
      for (const key of ["total", "debited", "remaining", "count"]) {
        document.getElementById(`payments-${key}`).textContent = data[key];
      }
      document.getElementById("payments-progress").style.width = `${data.percent}%`;
    })
    .catch((error) => {
      showErrorMessage(error.message || translate("error"));
    })
    .finally(() => {
      button.disabled = false;
    });
}
