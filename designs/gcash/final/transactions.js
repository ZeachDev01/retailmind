const menu = document.querySelector(".export");
const toggle = menu.querySelector("summary");
menu.addEventListener("keydown", event => {
    if (event.key === "Escape" && menu.open) {
        event.preventDefault();
        menu.open = false;
        toggle.focus();
    }
});
menu.querySelectorAll("a").forEach(action => {
    action.addEventListener("click", () => {
        menu.open = false;
        toggle.focus();
    });
});

const state = new URLSearchParams(window.location.search).get("state");
const example = [...document.querySelectorAll("[data-state]")].find(element => element.dataset.state === state);
if (example) example.hidden = false;
if (state === "empty" || state === "preparing") {
    menu.hidden = true;
    document.querySelector(".export-disabled").hidden = false;
}
if (state === "empty") {
    document.querySelector(".table-wrap").hidden = true;
    document.querySelector(".pagination").hidden = true;
}
