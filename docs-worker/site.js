const input = document.getElementById('search');
const links = [...document.querySelectorAll('#chapters a[data-title]')];
input?.addEventListener('input', () => {
  const query = input.value.trim().toLocaleLowerCase('id');
  for (const link of links) link.hidden = !link.dataset.title.includes(query);
  for (const heading of document.querySelectorAll('#chapters h2')) {
    let next = heading.nextElementSibling;
    let visible = false;
    while (next && next.tagName !== 'H2') {
      visible ||= !next.hidden;
      next = next.nextElementSibling;
    }
    heading.hidden = !visible;
  }
});
