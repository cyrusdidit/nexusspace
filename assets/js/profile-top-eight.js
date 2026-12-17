const topEightForm = document.querySelector('[data-top-eight-form]');

if (topEightForm) {
    const heading = topEightForm.querySelector('[data-fit-top-eight-heading]');
    const editButton = topEightForm.querySelector('[data-top-eight-edit]');
    const list = topEightForm.querySelector('[data-top-eight-list]');
    const picker = topEightForm.querySelector('[data-top-eight-picker]');
    const pool = topEightForm.querySelector('[data-top-eight-pool]');
    const actions = topEightForm.querySelector('[data-top-eight-actions]');
    const cancelButton = topEightForm.querySelector('[data-top-eight-cancel]');
    const saveButton = topEightForm.querySelector('[data-top-eight-save]');
    const inputs = topEightForm.querySelector('[data-top-eight-inputs]');
    const searchToggle = topEightForm.querySelector('[data-top-eight-search-toggle]');
    const searchPanel = topEightForm.querySelector('[data-top-eight-search-panel]');
    const searchInput = topEightForm.querySelector('[data-top-eight-search]');
    // Keep the floating picker under <body> so profile/sidebar stacking and
    // overflow rules cannot clip it when the Top 8 editor opens.
    if (picker && picker.parentElement !== document.body) document.body.append(picker);
    let originalTop = [];
    let originalPool = [];
    let draggedItem = null;
    let headingFitFrame = null;
    const storageKey = `nexusspace-top-eight-${topEightForm.dataset.profileId}`;

    const fitHeading = () => {
        if (!heading) return;
        heading.style.fontSize = '22px';
        let fontSize = 22;
        while (heading.scrollWidth > heading.clientWidth && fontSize > 11) {
            fontSize--;
            heading.style.fontSize = `${fontSize}px`;
        }
    };
    const scheduleHeadingFit = () => {
        if (headingFitFrame !== null) cancelAnimationFrame(headingFitFrame);
        headingFitFrame = requestAnimationFrame(() => {
            headingFitFrame = null;
            fitHeading();
        });
    };

    const itemsIn = (container) => Array.from(container?.querySelectorAll(':scope > [data-top-eight-item]') || []);
    const itemKey = (item) => `friend:${item.dataset.friendId}`;
    itemsIn(pool)
        .sort((first, second) => Number(second.dataset.lastInteraction || 0) - Number(first.dataset.lastInteraction || 0))
        .forEach((item) => pool.append(item));
    const updateControls = () => {
        const full = itemsIn(list).length >= 8;
        pool?.querySelectorAll('[data-top-eight-add]').forEach((button) => { button.disabled = full; });
    };
    const filterPool = () => {
        const query = searchInput?.value.trim().toLocaleLowerCase() || '';
        let visibleCount = 0;
        itemsIn(pool).forEach((item) => {
            const matches = item.textContent.toLocaleLowerCase().includes(query);
            item.hidden = query !== '' ? !matches : visibleCount >= 10;
            if (query === '' && !item.hidden) visibleCount++;
        });
    };
    const setSearchOpen = (open) => {
        if (!searchPanel || !searchToggle) return;
        searchPanel.hidden = !open;
        searchToggle.setAttribute('aria-expanded', String(open));
        if (open) {
            searchInput.focus();
        } else {
            searchInput.value = '';
            filterPool();
        }
        positionPicker();
    };
    const positionPicker = () => {
        if (!picker || picker.hidden) return;
        const bounds = topEightForm.getBoundingClientRect();
        const width = picker.offsetWidth;
        picker.style.left = `${Math.max(8, Math.min(bounds.right + 10, window.innerWidth - width - 8))}px`;
        picker.style.top = `${Math.max(8, Math.min(bounds.top, window.innerHeight - picker.offsetHeight - 8))}px`;
    };
    const setEditing = (editing) => {
        topEightForm.classList.toggle('is-editing', editing);
        actions.hidden = !editing;
        editButton.hidden = editing;
        picker.hidden = !editing;
        topEightForm.querySelectorAll('[data-top-eight-item]').forEach((item) => { item.draggable = editing; });
        updateControls();
        if (editing) positionPicker();
        else setSearchOpen(false);
    };
    const moveToTop = (item, before = null) => {
        if (item.parentElement !== list && itemsIn(list).length >= 8) return;
        list.insertBefore(item, before);
        if (!item.querySelector('[data-top-eight-remove]')) {
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'top-eight-remove';
            remove.dataset.profileStyle = 'top-eight.remove-control';
            remove.dataset.topEightRemove = '';
            remove.setAttribute('aria-label', 'Remove from Top 8');
            remove.textContent = '×';
            item.append(remove);
        }
        item.querySelector('[data-top-eight-add]')?.remove();
        updateControls();
        filterPool();
    };
    const moveToPool = (item) => {
        pool.append(item);
        item.querySelector('[data-top-eight-remove]')?.remove();
        if (!item.querySelector('[data-top-eight-add]')) {
            const add = document.createElement('button');
            add.type = 'button';
            add.dataset.profileStyle = 'top-eight.add-control';
            add.dataset.topEightAdd = '';
            add.setAttribute('aria-label', 'Add to Top 8');
            add.textContent = '✓';
            item.append(add);
        }
        updateControls();
        filterPool();
    };

    if (picker && pool) {
        try {
            const savedOrder = JSON.parse(window.localStorage.getItem(storageKey) || '[]');
            if (Array.isArray(savedOrder) && savedOrder.some((key) => typeof key === 'string' && key.startsWith('temp:'))) {
                window.localStorage.removeItem(storageKey);
            } else if (Array.isArray(savedOrder) && savedOrder.length) {
                const availableItems = new Map(
                    [...itemsIn(list), ...itemsIn(pool)].map((item) => [itemKey(item), item])
                );
                itemsIn(list).forEach(moveToPool);
                savedOrder.slice(0, 8).forEach((key) => {
                    const item = availableItems.get(key);
                    if (item) moveToTop(item);
                });
                itemsIn(pool).filter((item) => itemsIn(list).length < 8).forEach((item) => moveToTop(item));
            }
        } catch (error) {
            window.localStorage.removeItem(storageKey);
        }
    }

    editButton?.addEventListener('click', () => {
        originalTop = itemsIn(list);
        originalPool = itemsIn(pool);
        setEditing(true);
    });
    cancelButton?.addEventListener('click', () => {
        originalTop.forEach((item) => list.append(item));
        originalPool.forEach((item) => pool.append(item));
        originalTop.forEach((item) => {
            item.querySelector('[data-top-eight-add]')?.remove();
            if (!item.querySelector('[data-top-eight-remove]')) {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'top-eight-remove';
                button.dataset.profileStyle = 'top-eight.remove-control';
                button.dataset.topEightRemove = '';
                button.textContent = '×';
                item.append(button);
            }
        });
        originalPool.forEach((item) => {
            item.querySelector('[data-top-eight-remove]')?.remove();
            if (!item.querySelector('[data-top-eight-add]')) {
                const button = document.createElement('button');
                button.type = 'button';
                button.dataset.profileStyle = 'top-eight.add-control';
                button.dataset.topEightAdd = '';
                button.textContent = '✓';
                item.append(button);
            }
        });
        setEditing(false);
    });

    searchToggle?.addEventListener('click', () => setSearchOpen(searchPanel.hidden));
    searchInput?.addEventListener('input', filterPool);
    searchInput?.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') event.preventDefault();
        if (event.key === 'Escape') {
            event.preventDefault();
            setSearchOpen(false);
            searchToggle.focus();
        }
    });
    document.addEventListener('keydown', (event) => {
        if (!topEightForm.classList.contains('is-editing') || event.repeat) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            cancelButton.click();
        }
        if (event.key === 'Enter') {
            event.preventDefault();
            topEightForm.requestSubmit(saveButton);
        }
    });

    const handleItemClick = (event) => {
        const item = event.target.closest('[data-top-eight-item]');
        if (!item) return;
        if (event.target.closest('[data-top-eight-remove]')) moveToPool(item);
        if (event.target.closest('[data-top-eight-add]')) moveToTop(item);
    };
    topEightForm.addEventListener('click', handleItemClick);
    picker?.addEventListener('click', handleItemClick);
    topEightForm.addEventListener('dragstart', (event) => {
        draggedItem = event.target.closest('[data-top-eight-item]');
        if (!draggedItem || !topEightForm.classList.contains('is-editing')) return;
        draggedItem.classList.add('is-dragging');
        event.dataTransfer.effectAllowed = 'move';
    });
    list.addEventListener('dragover', (event) => {
        if (!draggedItem || (draggedItem.parentElement !== list && itemsIn(list).length >= 8)) return;
        event.preventDefault();
        const target = event.target.closest('[data-top-eight-item]');
        if (!target || target === draggedItem) return;
        const bounds = target.getBoundingClientRect();
        moveToTop(draggedItem, event.clientY < bounds.top + bounds.height / 2 ? target : target.nextSibling);
    });
    list.addEventListener('drop', (event) => {
        if (!draggedItem || itemsIn(list).length >= 8 && draggedItem.parentElement !== list) return;
        event.preventDefault();
        if (!event.target.closest('[data-top-eight-item]')) moveToTop(draggedItem);
    });
    pool?.addEventListener('dragover', (event) => { if (draggedItem) event.preventDefault(); });
    pool?.addEventListener('drop', (event) => {
        if (!draggedItem) return;
        event.preventDefault();
        moveToPool(draggedItem);
    });
    topEightForm.addEventListener('dragend', () => {
        draggedItem?.classList.remove('is-dragging');
        draggedItem = null;
    });
    topEightForm.addEventListener('submit', () => {
        window.localStorage.setItem(storageKey, JSON.stringify(itemsIn(list).slice(0, 8).map(itemKey)));
        inputs.replaceChildren();
        itemsIn(list).slice(0, 8).forEach((item) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'top_eight_slots[]';
            input.value = item.dataset.friendId || '';
            inputs.append(input);
        });
        while (inputs.children.length < 8) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'top_eight_slots[]';
            inputs.append(input);
        }
    });
    window.addEventListener('resize', () => {
        positionPicker();
        scheduleHeadingFit();
    });
    if ('ResizeObserver' in window) {
        new ResizeObserver(scheduleHeadingFit).observe(topEightForm);
    }
    document.fonts?.ready.then(scheduleHeadingFit);
    scheduleHeadingFit();
    filterPool();
}
