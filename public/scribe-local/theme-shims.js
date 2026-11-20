// Stand-ins for the highlight.js and Jets globals Scribe's default theme
// expects, so /docs loads no script from another host: code samples stay
// unhighlighted and the sidebar search filters by plain text.
window.hljs = window.hljs || {
    highlightAll: function () {},
    highlightElement: function () {},
};

window.Jets = window.Jets || function (options) {
    var input = document.querySelector(options.searchTag);

    if (!input) {
        return;
    }

    input.addEventListener('input', function () {
        var term = input.value.trim().toLowerCase();
        var parts = term.split(/\s+/).filter(Boolean);

        document.querySelectorAll(options.contentTag).forEach(function (item) {
            var text = item.textContent.toLowerCase();
            var match = parts.length === 0 || parts.some(function (part) {
                return text.indexOf(part) !== -1;
            });

            item.style.display = match ? '' : 'none';
        });

        if (typeof options.didSearch === 'function') {
            options.didSearch(term);
        }
    });
};
