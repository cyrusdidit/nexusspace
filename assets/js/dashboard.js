document.addEventListener('DOMContentLoaded', () => {
    const userSearch = document.querySelector('[data-live-user-search]');
    if (userSearch) {
        const searchToggle = document.querySelector('[data-dashboard-search-toggle]');
        const input = userSearch.elements.q;
        const results = userSearch.querySelector('.live-user-results');
        const status = userSearch.querySelector('[data-search-status]');
        const matches = userSearch.querySelector('[data-search-matches]');
        let timer;
        let request;
        let version = 0;

        const dismiss = () => {
            clearTimeout(timer);
            request?.abort();
            version++;
            results.hidden = true;
        };

        const search = (delay = 200) => {
            dismiss();
            const query = input.value.trim();
            matches.replaceChildren();
            if (!query) return;
            const currentVersion = version;
            results.hidden = false;
            status.textContent = 'Searching…';
            timer = setTimeout(async () => {
                request = new AbortController();
                try {
                    const url = new URL(userSearch.action);
                    url.search = new URLSearchParams({ q: query, format: 'json' });
                    const response = await fetch(url, { signal: request.signal, credentials: 'same-origin' });
                    const data = await response.json();
                    if (currentVersion !== version) return;
                    if (!response.ok) throw new Error(data.error || 'Search unavailable. Please try again.');
                    data.users.forEach((user) => {
                        const item = document.createElement('li');
                        const link = document.createElement('a');
                        link.href = `pages/profile.php?id=${encodeURIComponent(user.id)}`;
                        const avatar = document.createElement('span');
                        avatar.className = 'mini-avatar search-avatar';
                        avatar.setAttribute('aria-hidden', 'true');
                        avatar.textContent = user.username.charAt(0).toUpperCase();
                        if (user.avatar_path) {
                            try {
                                const appBaseUrl = new URL('../', userSearch.action);
                                const avatarUrl = new URL(user.avatar_path, appBaseUrl);
                                if (avatarUrl.origin === appBaseUrl.origin && ['http:', 'https:'].includes(avatarUrl.protocol)) {
                                    const picture = document.createElement('img');
                                    picture.alt = '';
                                    picture.src = avatarUrl.href;
                                    picture.addEventListener('error', () => {
                                        avatar.textContent = user.username.charAt(0).toUpperCase();
                                    });
                                    avatar.replaceChildren(picture);
                                }
                            } catch {
                                // Keep the initial if the saved picture address is invalid.
                            }
                        }
                        const name = document.createElement('span');
                        name.textContent = user.username;
                        link.append(avatar, name);
                        item.append(link);
                        matches.append(item);
                    });
                    status.textContent = data.users.length
                        ? (data.hasMore ? 'First 50 matches — type more to narrow your search.' : `${data.users.length} matching user${data.users.length === 1 ? '' : 's'}`)
                        : 'No users found.';
                } catch (error) {
                    if (currentVersion !== version || error.name === 'AbortError') return;
                    status.textContent = 'Search unavailable. Please try again or log in again.';
                }
            }, delay);
        };

        input.addEventListener('input', () => search());
        input.addEventListener('focus', () => { if (results.hidden) search(); });
        userSearch.addEventListener('submit', (event) => {
            event.preventDefault();
            search(0);
        });
        userSearch.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') dismiss();
            if (event.key === 'ArrowDown' && event.target === input && !results.hidden) {
                const first = matches.querySelector('a');
                if (first) { event.preventDefault(); first.focus(); }
            }
        });
        searchToggle?.addEventListener('click', () => {
            const willOpen = userSearch.hidden;
            userSearch.hidden = !willOpen;
            searchToggle.setAttribute('aria-expanded', String(willOpen));
            if (willOpen) {
                const notifications = document.querySelector('[data-notifications]');
                notifications?.classList.add('is-collapsed');
                notifications?.querySelector('.notifications-toggle')?.setAttribute('aria-expanded', 'false');
                input.focus();
            } else {
                dismiss();
            }
        });
        document.addEventListener('pointerdown', (event) => {
            if (!userSearch.contains(event.target) && !searchToggle?.contains(event.target)) {
                dismiss();
                userSearch.hidden = true;
                searchToggle?.setAttribute('aria-expanded', 'false');
            }
        });
        userSearch.addEventListener('focusout', (event) => {
            if (!userSearch.contains(event.relatedTarget)) dismiss();
        });
    }

    const zoomWarning = document.querySelector('[data-zoom-warning]');
    const dismissZoomWarning = document.querySelector('[data-dismiss-zoom-warning]');

    if (zoomWarning && dismissZoomWarning) {
        document.documentElement.style.zoom = '';
        sessionStorage.removeItem('nexusspace-dashboard-layout-zoom');
        sessionStorage.removeItem('nexusspace-zoom-warning-ignored');
        dismissZoomWarning.addEventListener('click', () => {
            zoomWarning.classList.add('is-dismissed');
            zoomWarning.hidden = true;
            zoomWarning.removeAttribute('open');
        });
    }

    const postContent = document.querySelector('[data-post-content]');
    const postTitleInput = document.querySelector('[data-post-title-input]');
    const postCharacterCount = document.querySelector('[data-post-character-count]');
    const postComposerBox = document.querySelector('[data-post-composer-box]');
    const postComposerExpand = document.querySelector('[data-post-composer-expand]');
    const postComposerClose = document.querySelector('[data-post-composer-close]');
    const postComposerCancel = document.querySelector('[data-post-composer-cancel]');
    const postAudienceSelect = document.querySelector('[data-post-audience-select]');
    const postAudienceValue = document.querySelector('[data-post-audience-value]');
    const postComposer = document.querySelector('[data-post-composer]');
    const postActionLockStatus = document.querySelector('[data-post-action-lock-status]');
    const postMediaInput = document.querySelector('[data-post-media-input]');
    const postMediaPreview = document.querySelector('[data-post-media-preview]');
    const postMediaPreviewContent = postMediaPreview?.querySelector('[data-post-media-preview-content]');
    const postMediaClear = postMediaPreview?.querySelector('[data-post-media-clear]');
    let postMediaObjectUrls = [];
    let postMediaValidationPending = 0;
    let postMediaSelectionVersion = 0;
    let postComposerSubmitting = false;
    let updatePostComposerSize = () => {};
    const setComposerActionActive = (active) => {
        if (active) document.body.dataset.postActionActive = 'compose';
        else if (document.body.dataset.postActionActive === 'compose') delete document.body.dataset.postActionActive;
        if (postActionLockStatus) {
            postActionLockStatus.textContent = active
                ? 'Finish or discard this post draft before editing another post.'
                : 'Finish or cancel the current post edit before starting a new post.';
            postActionLockStatus.hidden = !active && document.body.dataset.postActionActive !== 'edit';
        }
        document.dispatchEvent(new CustomEvent('nexus:post-action-change', { detail: { action: document.body.dataset.postActionActive || '' } }));
    };
    const setComposerLocked = (locked) => {
        const controlsLocked = locked || postComposerSubmitting;
        postComposer?.querySelectorAll('[data-post-title-input], [data-post-audience-select], [data-post-content], [data-post-media-input], [data-post-composer-close], [data-post-composer-expand], .post-submit-button').forEach((control) => {
            control.disabled = controlsLocked;
        });
        if (postComposerCancel) postComposerCancel.disabled = controlsLocked;
        if (postComposerExpand) postComposerExpand.title = locked ? 'Finish or cancel the current post edit first.' : 'Create a post';
        if (postActionLockStatus) {
            postActionLockStatus.textContent = locked
                ? 'Finish or cancel the current post edit before starting a new post.'
                : 'Finish or discard this post draft before editing another post.';
            postActionLockStatus.hidden = !locked && document.body.dataset.postActionActive !== 'compose';
        }
    };
    document.addEventListener('nexus:post-action-change', (event) => setComposerLocked(event.detail?.action === 'edit'));
    if (postComposerBox?.classList.contains('is-expanded')) document.body.dataset.postActionActive = 'compose';
    setComposerLocked(document.body.dataset.postActionActive === 'edit');
    if (document.body.dataset.postActionActive === 'compose') setComposerActionActive(true);
    if (postContent && postCharacterCount) {
        const updatePostCharacterCount = () => {
            const limit = Number(postContent.dataset.characterLimit) || 2500;
            postCharacterCount.textContent = `${Array.from(postContent.value).length}/${limit}`;
            updatePostComposerSize();
        };
        postContent.addEventListener('input', () => {
            const limit = Number(postContent.dataset.characterLimit) || 2500;
            const characters = Array.from(postContent.value);
            if (characters.length > limit) postContent.value = characters.slice(0, limit).join('');
            updatePostCharacterCount();
        });
        updatePostCharacterCount();
    }
    const postTitle = document.querySelector('[data-post-title-input]');
    postTitle?.addEventListener('input', () => {
        const limit = Number(postTitle.dataset.characterLimit) || 100;
        const characters = Array.from(postTitle.value);
        if (characters.length > limit) postTitle.value = characters.slice(0, limit).join('');
    });
    const expandPostComposer = () => {
        if (document.body.dataset.postActionActive === 'edit') return;
        postComposerBox?.classList.add('is-expanded');
        if (postComposerExpand) {
            postComposerExpand.title = 'Create a post';
            postComposerExpand.setAttribute('aria-label', 'Create a post');
        }
        setComposerActionActive(true);
        updatePostComposerSize();
    };
    const collapsePostComposer = () => {
        if (!postComposerBox?.classList.contains('is-expanded')) return;
        postComposerBox.classList.remove('is-expanded');
        if (postComposer?.contains(document.activeElement)) document.activeElement.blur();
        if (postComposerExpand) {
            postComposerExpand.title = 'Continue writing your post';
            postComposerExpand.setAttribute('aria-label', 'Continue writing your post');
        }
    };
    postComposerExpand?.addEventListener('click', () => {
        expandPostComposer();
        postContent?.focus();
    });
    postComposerClose?.addEventListener('click', collapsePostComposer);
    postComposerCancel?.addEventListener('click', () => {
        if (postComposerSubmitting) return;
        if (postTitleInput) postTitleInput.value = '';
        if (postContent) {
            postContent.value = '';
            postContent.dispatchEvent(new Event('input'));
        }
        if (postAudienceSelect) {
            postAudienceSelect.value = 'friends';
            postAudienceSelect.dispatchEvent(new Event('change'));
        }
        clearPostMedia();
        collapsePostComposer();
        setComposerActionActive(false);
        if (postComposerExpand) {
            postComposerExpand.title = 'Create a post';
            postComposerExpand.setAttribute('aria-label', 'Create a post');
        }
    });
    const updatePostAudienceLabel = () => {
        if (!postAudienceSelect || !postAudienceValue) return;
        if (postAudienceSelect.value === 'friends') {
            const firstLine = document.createElement('span');
            const secondLine = document.createElement('span');
            firstLine.textContent = 'Friends';
            secondLine.textContent = 'Only';
            postAudienceValue.replaceChildren(firstLine, secondLine);
        } else {
            postAudienceValue.textContent = 'Public';
        }
    };
    postAudienceSelect?.addEventListener('change', updatePostAudienceLabel);
    updatePostAudienceLabel();
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || event.defaultPrevented || event.isComposing) return;
        collapsePostComposer();
    });
    postContent?.addEventListener('focus', expandPostComposer);

    updatePostComposerSize = () => {
        if (!postContent || !postComposerBox || !postComposerBox.classList.contains('is-expanded')) return;
        postComposerBox.style.setProperty('--post-textarea-height', '0px');
        postContent.style.height = 'auto';
        const minimum = postComposerBox.classList.contains('has-media') ? 42 : 110;
        const contentHeight = postContent.scrollHeight;
        const textHeight = Math.min(420, Math.max(minimum, contentHeight));
        postContent.style.height = '';
        postComposerBox.classList.toggle('is-text-scrollable', contentHeight > 420);
        postComposerBox.style.setProperty('--post-textarea-height', `${textHeight}px`);
        postComposerBox.style.setProperty('--post-composer-text-height', `${textHeight}px`);
        const previewHeight = Number(postComposerBox.dataset.previewHeight || 0);
        if (previewHeight > 0) postComposerBox.style.setProperty('--post-composer-media-height', `${textHeight + previewHeight + 46}px`);
    };
    updatePostComposerSize();

    const clearPostMedia = () => {
        postMediaSelectionVersion++;
        postMediaValidationPending = 0;
        postMediaObjectUrls.forEach((url) => URL.revokeObjectURL(url));
        postMediaObjectUrls = [];
        if (postMediaInput) postMediaInput.value = '';
        postMediaPreviewContent?.replaceChildren();
        if (postMediaPreview) postMediaPreview.hidden = true;
        postComposerBox?.classList.remove('has-media');
        postComposerBox?.style.removeProperty('--post-media-preview-height');
        postComposerBox?.style.removeProperty('--post-composer-media-height');
        if (postComposerBox) delete postComposerBox.dataset.previewHeight;
        updatePostComposerSize();
    };
    postMediaInput?.addEventListener('change', () => {
        const selectionVersion = ++postMediaSelectionVersion;
        const files = [...(postMediaInput.files || [])];
        postMediaValidationPending = 0;
        postMediaObjectUrls.forEach((url) => URL.revokeObjectURL(url));
        postMediaObjectUrls = [];
        postMediaPreviewContent?.replaceChildren();
        postMediaPreviewContent?.classList.remove('is-multiple');
        if (postMediaPreview) postMediaPreview.hidden = true;
        postComposerBox?.classList.remove('has-media');
        postComposerBox?.style.removeProperty('--post-media-preview-height');
        postComposerBox?.style.removeProperty('--post-composer-media-height');
        if (postComposerBox) delete postComposerBox.dataset.previewHeight;
        if (!files.length) return;
        if (files.length > 5) {
            window.alert('Attach up to five media files per post.');
            postMediaInput.value = '';
            return;
        }
        for (const file of files) {
            const image = file.type.startsWith('image/');
            const video = file.type === 'video/mp4' || file.type === 'video/webm';
            const limit = image ? 10 * 1024 * 1024 : 120 * 1024 * 1024;
            if ((!image && !video) || file.size > limit) {
                window.alert(!image && !video ? 'Choose JPG, PNG, WebP, GIF, MP4, or WebM files.' : `${image ? 'Images' : 'Videos'} must be ${image ? '10' : '120'}MB or smaller.`);
                clearPostMedia();
                return;
            }
            if (video) postMediaValidationPending++;
        }
        const setPreviewHeight = (previewHeight) => {
            if (!postComposerBox) return;
            postComposerBox.dataset.previewHeight = String(previewHeight);
            postComposerBox.style.setProperty('--post-media-preview-height', `${previewHeight}px`);
            updatePostComposerSize();
        };
        if (files.length > 1) {
            postMediaPreviewContent?.classList.add('is-multiple');
            setPreviewHeight(Math.min(420, Math.ceil(files.length / 2) * 132));
        }
        files.forEach((file, index) => {
            const image = file.type.startsWith('image/');
            const preview = document.createElement(image ? 'img' : 'video');
            const previewItem = document.createElement('span');
            const removePreview = document.createElement('button');
            previewItem.className = 'post-media-preview-item';
            removePreview.type = 'button';
            removePreview.dataset.postMediaPreviewRemove = String(index);
            removePreview.setAttribute('aria-label', `Remove selected media ${index + 1}`);
            removePreview.textContent = '\u00d7';
            const objectUrl = URL.createObjectURL(file);
            postMediaObjectUrls.push(objectUrl);
            preview.src = objectUrl;
            preview.alt = image ? `Selected post attachment ${index + 1}` : '';
            if (!image) {
                preview.controls = true;
                preview.muted = true;
                preview.preload = 'metadata';
                preview.addEventListener('loadedmetadata', () => {
                    if (selectionVersion !== postMediaSelectionVersion) return;
                    postMediaValidationPending = Math.max(0, postMediaValidationPending - 1);
                    if (preview.duration > 3600) {
                        window.alert('Videos can be no longer than one hour.');
                        clearPostMedia();
                    }
                }, { once: true });
                preview.addEventListener('error', () => {
                    if (selectionVersion === postMediaSelectionVersion) postMediaValidationPending = Math.max(0, postMediaValidationPending - 1);
                }, { once: true });
            }
            if (files.length === 1) {
                const sizePreview = () => {
                    const mediaWidth = image ? preview.naturalWidth : preview.videoWidth;
                    const mediaHeight = image ? preview.naturalHeight : preview.videoHeight;
                    if (!mediaWidth || !mediaHeight || !postComposerBox) return;
                    const previewWidth = Math.max(1, (postComposerBox.clientWidth * 0.5) - 6);
                    setPreviewHeight(Math.min(420, Math.max(140, Math.round(previewWidth * mediaHeight / mediaWidth))));
                };
                preview.addEventListener(image ? 'load' : 'loadedmetadata', sizePreview, { once: true });
            }
            previewItem.append(preview, removePreview);
            postMediaPreviewContent?.append(previewItem);
        });
        if (postMediaPreview) postMediaPreview.hidden = false;
        postComposerBox?.classList.add('is-expanded', 'has-media');
        updatePostComposerSize();
    });
    postMediaPreviewContent?.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-post-media-preview-remove]');
        if (!remove || !postMediaInput) return;
        const removeIndex = Number(remove.dataset.postMediaPreviewRemove);
        const transfer = new DataTransfer();
        [...postMediaInput.files].forEach((file, index) => { if (index !== removeIndex) transfer.items.add(file); });
        postMediaInput.files = transfer.files;
        postMediaInput.dispatchEvent(new Event('change', { bubbles: true }));
    });
    postMediaClear?.addEventListener('click', clearPostMedia);
    postComposer?.addEventListener('submit', (event) => {
        event.preventDefault();
        if (postMediaValidationPending > 0) {
            window.alert('Wait a moment while the selected video is checked.');
            return;
        }
        if (!postTitleInput?.value.trim() && !postContent?.value.trim() && !postMediaInput?.files?.length) {
            postContent?.setCustomValidity('Add a title, write something, or attach media.');
            postContent?.reportValidity();
            postContent?.setCustomValidity('');
            return;
        }
        const submit = postComposer.querySelector('[type="submit"]');
        const uploadState = postComposer.querySelector('[data-post-upload-state]');
        const progress = postComposer.querySelector('[data-post-upload-progress]');
        const status = postComposer.querySelector('[data-post-upload-status]');
        const xhr = new XMLHttpRequest();
        // Capture successful controls before locking the composer. Disabled
        // controls are omitted from FormData, which otherwise made the server
        // receive an empty title/content/media payload.
        const formData = new FormData(postComposer);
        const submitUrl = postComposer.getAttribute('action') || window.location.href;
        xhr.open('POST', submitUrl);
        xhr.setRequestHeader('Accept', 'application/json');
        if (submit) submit.disabled = true;
        postComposerSubmitting = true;
        setComposerLocked(false);
        if (uploadState) uploadState.hidden = false;
        uploadState?.classList.remove('has-error');
        if (progress) progress.value = 0;
        if (status) status.textContent = 'Publishing...';
        xhr.upload.addEventListener('progress', (uploadEvent) => {
            if (!uploadEvent.lengthComputable) return;
            const percent = Math.round((uploadEvent.loaded / uploadEvent.total) * 100);
            if (progress) progress.value = percent;
            if (status) status.textContent = `Uploading ${percent}%`;
        });
        xhr.addEventListener('load', () => {
            let data;
            try {
                data = JSON.parse(xhr.responseText);
            } catch {
                data = {
                    ok: false,
                    error: xhr.status === 404
                        ? 'The post submission address could not be found. Refresh the page and try again.'
                        : xhr.status === 413
                            ? 'The server rejected this upload because it is too large. Your draft is still here; try a smaller file.'
                            : xhr.status
                                ? `The server could not publish this post (HTTP ${xhr.status}). Your draft is still here; try again.`
                                : 'The server returned an unreadable response. Your draft is still here; try again.',
                };
            }
            if (xhr.status < 200 || xhr.status >= 300 || !data.ok) {
                if (status) status.textContent = data.error || (xhr.status
                    ? `The post could not be published (server returned ${xhr.status}). Your draft is still here; try again.`
                    : 'The post could not be published. Your draft is still here; check your connection and try again.');
                uploadState?.classList.add('has-error');
                postComposerSubmitting = false;
                setComposerLocked(document.body.dataset.postActionActive === 'edit');
                return;
            }
            if (status) status.textContent = 'Published.';
            if (postTitleInput) postTitleInput.value = '';
            postContent.value = '';
            postContent.dispatchEvent(new Event('input'));
            clearPostMedia();
            postComposerBox?.classList.remove('is-expanded');
            setComposerActionActive(false);
            postComposerSubmitting = false;
            setComposerLocked(false);
            if (postComposerExpand) {
                postComposerExpand.title = 'Create a post';
                postComposerExpand.setAttribute('aria-label', 'Create a post');
            }
            window.dispatchEvent(new CustomEvent('nexusspace:posts-refresh'));
            if (submit) submit.disabled = false;
            window.setTimeout(() => { if (uploadState) uploadState.hidden = true; }, 1200);
        });
        xhr.addEventListener('error', () => {
            if (status) status.textContent = 'The upload connection failed. Your draft is still here; check your connection and try again.';
            uploadState?.classList.add('has-error');
            postComposerSubmitting = false;
            setComposerLocked(document.body.dataset.postActionActive === 'edit');
        });
        xhr.addEventListener('abort', () => {
            if (status) status.textContent = 'The post upload was interrupted. Your draft is still here; try again.';
            uploadState?.classList.add('has-error');
            postComposerSubmitting = false;
            setComposerLocked(document.body.dataset.postActionActive === 'edit');
        });
        xhr.send(formData);
    });

    const notificationsPanel = document.querySelector('[data-notifications]');

    if (notificationsPanel) {
        const notificationToggle = notificationsPanel.querySelector('.notifications-toggle');
        const notificationBadge = notificationsPanel.querySelector('[data-notification-badge]');
        const notificationBell = notificationsPanel.querySelector('[data-notification-bell]');
        const notificationChevron = notificationsPanel.querySelector('[data-notification-chevron]');
        const notificationsPopover = notificationsPanel.querySelector('.notifications-popover');
        const notificationList = notificationsPanel.querySelector('[data-notifications-list]');
        const readAllButton = notificationsPanel.querySelector('[data-read-all-notifications]');
        const notificationsFeed = notificationsPanel.querySelector('[data-notifications-feed]');
        const notificationFilter = notificationsPanel.querySelector('[data-notification-filter]');
        const notificationCount = notificationsPanel.querySelector('[data-notification-count]');
        const notificationsEndpoint = document.body.dataset.notificationsEndpoint;
        const notificationsCsrf = document.body.dataset.notificationsCsrf;
        let unreadTotal = 0;
        let notificationCloseTimer;
        const closeNotifications = () => {
            clearTimeout(notificationCloseTimer);
            notificationsPanel.classList.add('is-collapsed');
            notificationToggle?.setAttribute('aria-expanded', 'false');
            if (notificationChevron) notificationChevron.textContent = 'v';
        };
        const scheduleNotificationClose = () => {
            clearTimeout(notificationCloseTimer);
            notificationCloseTimer = window.setTimeout(closeNotifications, 5000);
        };
        const postNotificationAction = (action, notificationId = '') => {
            if (!notificationsEndpoint || !notificationsCsrf) return;
            const body = new FormData();
            body.set('action', action);
            body.set('csrf_token', notificationsCsrf);
            if (notificationId) body.set('notification_id', notificationId);
            fetch(notificationsEndpoint, { method: 'POST', body, credentials: 'same-origin', keepalive: true }).catch(() => {});
        };
        const markRead = (item, persist = true) => {
            if (item.dataset.unread !== 'true') return;
            item.dataset.unread = 'false';
            item.classList.remove('is-unread');
            unreadTotal = Math.max(0, unreadTotal - 1);
            if (persist) postNotificationAction('read', item.dataset.notificationId);
        };

        const updateUnreadCount = () => {
            const unreadCount = unreadTotal;

            if (notificationBadge) {
                notificationBadge.hidden = unreadCount === 0;
                notificationBadge.textContent = '';
            }
            if (notificationCount) {
                notificationCount.hidden = unreadCount === 0;
                notificationCount.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
                notificationCount.setAttribute('aria-label', `${unreadCount} unread notification${unreadCount === 1 ? '' : 's'}`);
            }
            if (notificationBell) {
                notificationBell.src = unreadCount > 0 ? notificationBell.dataset.unreadSrc : notificationBell.dataset.defaultSrc;
            }
            if (notificationToggle) {
                notificationToggle.setAttribute('aria-label', unreadCount > 0 ? `Notifications, ${unreadCount} unread` : 'Notifications');
            }
        };

        updateUnreadCount();

        const notificationCategory = (type) => ({
            post_comment: 'comments',
            comment_reply: 'replies',
            comment_pin: 'pins',
            message: 'messages',
            friend_request: 'friends',
            friend_accept: 'friends',
        })[type] || 'other';
        const applyNotificationFilter = () => {
            if (!notificationsFeed) return;
            const selected = notificationFilter?.value || 'all';
            let visibleCount = 0;
            notificationsFeed.querySelectorAll('[data-notification-item]').forEach((item) => {
                item.hidden = selected !== 'all' && item.dataset.notificationCategory !== selected;
                if (!item.hidden) visibleCount++;
            });
            let empty = notificationsFeed.querySelector('[data-notification-empty]');
            if (!empty) {
                empty = document.createElement('p');
                empty.className = 'notification-empty';
                empty.dataset.notificationEmpty = '';
                notificationsFeed.append(empty);
            }
            empty.textContent = selected === 'all' ? 'No notifications yet.' : `No ${notificationFilter.selectedOptions[0].text.toLowerCase()} notifications.`;
            empty.hidden = visibleCount > 0;
        };
        notificationFilter?.addEventListener('change', applyNotificationFilter);

        if (notificationsFeed && notificationsEndpoint) {
            let fetching = false;
            const refreshNotifications = async () => {
                if (fetching) return;
                fetching = true;
                try {
                    const response = await fetch(notificationsEndpoint, { credentials: 'same-origin', cache: 'no-store' });
                    if (!response.ok) return;
                    const data = await response.json();
                    unreadTotal = Number(data.unreadTotal) || 0;
                    notificationsFeed.replaceChildren();
                    data.notifications.forEach((notification) => {
                        const item = document.createElement('p');
                        item.className = `notification-item${notification.is_read ? '' : ' is-unread'}`;
                        item.dataset.notificationItem = '';
                        item.dataset.notificationId = notification.id;
                        item.dataset.notificationCategory = notificationCategory(notification.type);
                        item.dataset.unread = notification.is_read ? 'false' : 'true';
                        const link = document.createElement('a');
                        link.href = notification.url;
                        link.textContent = notification.text;
                        const time = document.createElement('time');
                        time.dateTime = notification.created_at.replace(' ', 'T');
                        time.textContent = new Date(notification.created_at.replace(' ', 'T')).toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
                        item.append(link, time);
                        notificationsFeed.append(item);
                    });
                    applyNotificationFilter();
                    updateUnreadCount();
                } catch {
                    // Retain existing notifications during a temporary connection failure.
                } finally {
                    fetching = false;
                }
            };
            refreshNotifications();
            window.setInterval(refreshNotifications, 3000);
            window.addEventListener('focus', refreshNotifications);
        }

        if (readAllButton) {
            readAllButton.addEventListener('click', () => {
                notificationsPanel.querySelectorAll('[data-notification-item]').forEach((item) => {
                    markRead(item, false);
                });
                unreadTotal = 0;
                postNotificationAction('read_all');
                updateUnreadCount();
            });
        }

        if (notificationToggle) {
            notificationToggle.addEventListener('click', () => {
                const isCollapsed = notificationsPanel.classList.toggle('is-collapsed');
                notificationToggle.setAttribute('aria-expanded', String(!isCollapsed));
                const userSearchPanel = document.querySelector('[data-live-user-search]');
                const userSearchToggle = document.querySelector('[data-dashboard-search-toggle]');
                if (!isCollapsed && userSearchPanel) {
                    userSearchPanel.hidden = true;
                    userSearchToggle?.setAttribute('aria-expanded', 'false');
                }

                if (notificationChevron) {
                    notificationChevron.textContent = isCollapsed ? 'v' : '^';
                }
                if (isCollapsed) clearTimeout(notificationCloseTimer);
                else scheduleNotificationClose();
            });
        }

        notificationsPopover?.addEventListener('pointerenter', () => clearTimeout(notificationCloseTimer));
        notificationsPopover?.addEventListener('pointerleave', scheduleNotificationClose);
        document.addEventListener('pointerdown', (event) => {
            if (!notificationsPanel.classList.contains('is-collapsed') && !notificationsPanel.contains(event.target)) {
                closeNotifications();
            }
        });

        if (notificationList) {
            notificationList.addEventListener('pointerover', (event) => {
                const notificationItem = event.target.closest('[data-notification-item]');

                if (!notificationItem || notificationItem.dataset.unread !== 'true') {
                    return;
                }

                markRead(notificationItem);
                updateUnreadCount();
            });
            notificationList.addEventListener('click', (event) => {
                const item = event.target.closest('[data-notification-item]');
                if (item) { markRead(item); updateUnreadCount(); }
            });
        }
    }

    const statusInput = document.querySelector('[data-status-input]');

    if (statusInput) {
        const statusPencil = statusInput.form.querySelector('[data-status-edit-pencil]');
        const savedStatus = statusInput.value.trim();
        let statusSubmitting = false;
        const saveStatus = () => {
            if (statusSubmitting || statusInput.value.trim() === savedStatus) return;
            statusSubmitting = true;
            statusInput.form.requestSubmit();
        };
        statusInput.addEventListener('input', () => { statusInput.title = statusInput.value.trim(); });
        statusInput.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                saveStatus();
                if (!statusSubmitting) statusInput.blur();
            }
        });
        statusInput.addEventListener('blur', saveStatus);
        statusPencil?.addEventListener('pointerdown', (event) => event.preventDefault());
        statusPencil?.addEventListener('click', () => {
            statusInput.focus();
            const end = statusInput.value.length;
            statusInput.setSelectionRange(end, end);
        });
    }

    const statusVisibilityEndpoint = document.body.dataset.statusVisibilityEndpoint;
    const statusVisibilityCsrf = document.body.dataset.statusVisibilityCsrf;
    const statusVisibilityButtons = [...document.querySelectorAll('[data-status-visibility-toggle]')];
    const statusTypeLabels = { custom: 'custom', spotify: 'Spotify', steam: 'Steam' };
    const renderStatusVisibility = (button, audience) => {
        const visible = audience !== 'none';
        const label = statusTypeLabels[button.dataset.statusType] || 'status';
        button.dataset.statusAudience = audience;
        button.setAttribute('aria-pressed', String(visible));
        button.setAttribute('aria-label', visible ? `Hide ${label} status from everyone` : `Show ${label} status to friends`);
        button.title = visible ? 'Visible to friends' : 'Hidden from everyone';
    };
    statusVisibilityButtons.forEach((button) => {
        renderStatusVisibility(button, button.dataset.statusAudience || 'friends');
        button.addEventListener('pointerdown', (event) => event.preventDefault());
        button.addEventListener('click', async () => {
            if (!statusVisibilityEndpoint || !statusVisibilityCsrf || button.disabled) return;
            const audience = button.dataset.statusAudience === 'none' ? 'friends' : 'none';
            const formData = new FormData();
            formData.set('csrf_token', statusVisibilityCsrf);
            formData.set('type', button.dataset.statusType);
            formData.set('audience', audience);
            button.disabled = true;
            try {
                const response = await fetch(statusVisibilityEndpoint, {
                    method: 'POST',
                    body: formData,
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                });
                const data = await response.json();
                if (!response.ok || !data.ok) throw new Error(data.error || 'Visibility could not be changed.');
                renderStatusVisibility(button, data.audience);
            } catch (error) {
                button.title = error.message || 'Visibility could not be changed.';
            } finally {
                button.disabled = false;
            }
        });
    });

    const appearanceToggle = document.querySelector('[data-dashboard-appearance-toggle]');
    const appearancePanel = document.querySelector('[data-dashboard-appearance-panel]');
    const appearanceClose = document.querySelector('[data-dashboard-appearance-close]');
    const appearanceForm = document.querySelector('[data-dashboard-appearance-form]');
    const appearanceRegionInput = document.querySelector('[data-dashboard-region]');
    const dashboardUserHeaderEdit = document.querySelector('[data-dashboard-user-header-edit]');
    const appearanceStatus = document.querySelector('[data-dashboard-appearance-status]');
    const dashboardBackground = document.querySelector('[data-dashboard-background]');
    const dashboardUserHeader = document.querySelector('[data-dashboard-user-header]');
    const backgroundSurface = document.querySelector('[data-dashboard-background-surface]');
    const backgroundPreview = document.querySelector('[data-dashboard-background-preview]');
    const backgroundColor = document.querySelector('[data-dashboard-background-color]');
    const backgroundValue = document.querySelector('[data-dashboard-background-value]');
    const backgroundModes = [...document.querySelectorAll('[data-dashboard-background-mode]')];
    const colorOption = document.querySelector('[data-dashboard-color-option]');
    const imageOption = document.querySelector('[data-dashboard-image-option]');
    const imageInput = document.querySelector('[data-dashboard-background-image]');
    const imageFits = [...document.querySelectorAll('[data-dashboard-image-fit]')];
    const imageBlur = document.querySelector('[data-dashboard-image-blur]');
    const imageBlurValue = document.querySelector('[data-dashboard-image-blur-value]');
    const imageRemove = document.querySelector('[data-dashboard-image-remove]');
    const resetOpen = document.querySelector('[data-dashboard-reset-open]');
    const resetDialog = document.querySelector('[data-dashboard-reset-dialog]');
    const resetConfirm = document.querySelector('[data-dashboard-reset-confirm]');
    const resetCancelButtons = [...document.querySelectorAll('[data-dashboard-reset-cancel]')];
    const copySettings = document.querySelector('[data-dashboard-copy-settings]');
    const appearanceToast = document.querySelector('[data-dashboard-toast]');
    const appearanceToastMessage = document.querySelector('[data-dashboard-toast-message]');
    const appearanceToastClose = document.querySelector('[data-dashboard-toast-close]');
    const positionXInput = document.querySelector('[data-dashboard-position-x]');
    const positionYInput = document.querySelector('[data-dashboard-position-y]');
    const imageZoomValue = document.querySelector('[data-dashboard-image-zoom-value]');
    const cropDialog = document.querySelector('[data-dashboard-crop-dialog]');
    const cropCanvas = document.querySelector('[data-dashboard-crop-canvas]');
    const cropZoomInput = document.querySelector('[data-dashboard-crop-zoom]');
    const cropSave = document.querySelector('[data-dashboard-crop-save]');
    const cropCancelButtons = [...document.querySelectorAll('[data-dashboard-crop-cancel]')];
    const cropStatus = document.querySelector('[data-dashboard-crop-status]');
    let backgroundThumbnail = document.querySelector('[data-dashboard-background-thumbnail]');
    let previewImageUrl = '';
    let toastTimer;

    const hideToast = () => {
        if (!appearanceToast || appearanceToast.hidden) return;
        window.clearTimeout(toastTimer);
        appearanceToast.classList.add('is-hiding');
        window.setTimeout(() => {
            appearanceToast.hidden = true;
            appearanceToast.classList.remove('is-hiding');
        }, 170);
    };

    const showToast = (message) => {
        if (!appearanceToast || !appearanceToastMessage) return;
        window.clearTimeout(toastTimer);
        appearanceToast.classList.remove('is-hiding');
        appearanceToastMessage.textContent = message;
        appearanceToast.hidden = false;
        toastTimer = window.setTimeout(hideToast, 3000);
    };

    appearanceToastClose?.addEventListener('click', hideToast);

    const friendPinMessages = {
        updated: 'Dashboard friend pins updated.',
        limit: 'You can pin up to 3 friends. Unpin one before adding another.',
        error: 'Could not update dashboard friend pins. Please try again.',
    };
    const dashboardUrl = new URL(window.location.href);
    const friendPinResult = dashboardUrl.searchParams.get('friend_pin');
    if (friendPinResult && friendPinMessages[friendPinResult]) {
        showToast(friendPinMessages[friendPinResult]);
        dashboardUrl.searchParams.delete('friend_pin');
        window.history.replaceState({}, '', `${dashboardUrl.pathname}${dashboardUrl.search}${dashboardUrl.hash}`);
    }

    if (appearanceToggle && appearancePanel) {
        const setAppearanceOpen = (open) => {
            appearancePanel.hidden = !open;
            appearanceToggle.setAttribute('aria-expanded', String(open));
            document.body.classList.toggle('is-editing-dashboard-appearance', open);
            if (open) backgroundColor?.focus();
        };

        setAppearanceOpen(false);
        appearanceToggle.addEventListener('click', () => setAppearanceOpen(appearancePanel.hidden));
        appearanceClose?.addEventListener('click', () => setAppearanceOpen(false));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !appearancePanel.hidden && !cropDialog?.open && !resetDialog?.open) {
                setAppearanceOpen(false);
                appearanceToggle.focus();
            }
        });

        setAppearanceOpen(appearancePanel.dataset.open === 'true');
    }

    dashboardUserHeaderEdit?.addEventListener('click', () => {
        if (appearanceRegionInput) appearanceRegionInput.value = 'dashboard_header';
        const url = new URL(window.location.href);
        url.searchParams.set('appearance_region', 'dashboard_header');
        url.searchParams.set('appearance_open', '1');
        window.location.assign(url);
    });

    if (backgroundColor && dashboardBackground) {
        backgroundColor.addEventListener('input', () => {
            if (appearanceRegionInput?.value === 'dashboard_header' && dashboardUserHeader) {
                dashboardUserHeader.style.setProperty('--dashboard-user-header-image', 'none');
                dashboardUserHeader.style.setProperty('--dashboard-user-header-color', backgroundColor.value);
                dashboardUserHeader.dataset.userHeaderColor = 'true';
            } else {
                dashboardBackground.style.backgroundColor = backgroundColor.value;
            }
            if (backgroundValue) backgroundValue.value = backgroundColor.value.toUpperCase();
        });
    }

    const applyBackgroundImage = () => {
        if (!appearancePanel) return;
        const imageUrl = previewImageUrl || appearancePanel.dataset.savedImage;
        if (appearanceRegionInput?.value === 'dashboard_header' && dashboardUserHeader) {
            if (!imageUrl) return;
            if (imageUrl === 'assets/images/y2k-sky-water.png') {
                dashboardUserHeader.style.removeProperty('--dashboard-user-header-image');
            } else {
                dashboardUserHeader.style.setProperty('--dashboard-user-header-image', `url("${imageUrl}")`);
            }
            dashboardUserHeader.style.removeProperty('--dashboard-user-header-color');
            delete dashboardUserHeader.dataset.userHeaderColor;
            return;
        }
        if (!backgroundSurface || !backgroundPreview) return;
        backgroundSurface.hidden = !imageUrl;
        if (!imageUrl) return;
        const imageFit = imageFits.find((control) => control.checked)?.value || 'cover';
        const positionX = Number(positionXInput?.value || 50);
        const positionY = Number(positionYInput?.value || 50);
        const zoom = Number(imageZoomValue?.value || 1);
        if (imageFit === 'tile') {
            backgroundPreview.hidden = true;
            backgroundSurface.style.backgroundImage = `url("${imageUrl}")`;
            backgroundSurface.style.backgroundRepeat = 'repeat';
            backgroundSurface.style.backgroundSize = 'auto';
        } else {
            backgroundSurface.style.backgroundImage = 'none';
            backgroundPreview.hidden = false;
            backgroundPreview.src = imageUrl;
            backgroundPreview.style.objectFit = imageFit === 'contain' ? 'contain' : 'cover';
            backgroundPreview.style.objectPosition = `${positionX}% ${positionY}%`;
            backgroundPreview.style.transform = `scale(${zoom})`;
            backgroundPreview.style.transformOrigin = `${positionX}% ${positionY}%`;
        }
        backgroundSurface.style.filter = `blur(${imageBlur?.value || 0}px)`;
    };

    const setBackgroundMode = (mode) => {
        if (colorOption) colorOption.hidden = mode !== 'color';
        if (imageOption) imageOption.hidden = mode !== 'image';
        if (mode === 'color') {
            if (appearanceRegionInput?.value === 'dashboard_header' && dashboardUserHeader && backgroundColor) {
                dashboardUserHeader.style.setProperty('--dashboard-user-header-image', 'none');
                dashboardUserHeader.style.setProperty('--dashboard-user-header-color', backgroundColor.value);
                dashboardUserHeader.dataset.userHeaderColor = 'true';
            } else if (backgroundSurface) {
                backgroundSurface.hidden = true;
            }
        } else {
            applyBackgroundImage();
        }
    };

    backgroundModes.forEach((control) => control.addEventListener('change', () => {
        if (control.checked) setBackgroundMode(control.value);
    }));

    imageFits.forEach((control) => control.addEventListener('change', () => {
        if (control.checked) applyBackgroundImage();
    }));

    imageBlur?.addEventListener('input', () => {
        if (appearanceRegionInput?.value !== 'dashboard_header' && backgroundSurface) backgroundSurface.style.filter = `blur(${imageBlur.value}px)`;
        if (imageBlurValue) imageBlurValue.value = `${imageBlur.value}px`;
    });

    const showImagePreview = (imageUrl) => {
        if (!imageUrl) return;
        applyBackgroundImage();
        if (!backgroundThumbnail) return;
        if (backgroundThumbnail.tagName === 'IMG') {
            backgroundThumbnail.src = imageUrl;
            return;
        }
        const image = document.createElement('img');
        image.className = 'dashboard-background-thumbnail';
        image.src = imageUrl;
        image.alt = 'Selected dashboard background';
        image.dataset.dashboardBackgroundThumbnail = '';
        backgroundThumbnail.replaceWith(image);
        backgroundThumbnail = image;
    };

    if (imageInput && cropDialog && cropCanvas && cropZoomInput && cropSave) {
        const context = cropCanvas.getContext('2d');
        const cropImage = new Image();
        let sourceUrl = '';
        let baseScale = 1;
        let zoom = 1;
        let centerX = cropCanvas.width / 2;
        let centerY = cropCanvas.height / 2;
        let pointer = null;
        let cropIsGif = false;

        const configureCropFrame = () => {
            const cropTarget = appearanceRegionInput?.value === 'dashboard_header' ? dashboardUserHeader : dashboardBackground;
            const bounds = cropTarget?.getBoundingClientRect();
            const targetWidth = Math.max(1, bounds?.width || window.innerWidth);
            const targetHeight = Math.max(1, bounds?.height || window.innerHeight);
            const aspectRatio = targetWidth / targetHeight;
            const longSide = 1280;
            if (aspectRatio >= 1) {
                cropCanvas.width = longSide;
                cropCanvas.height = Math.max(1, Math.round(longSide / aspectRatio));
            } else {
                cropCanvas.height = longSide;
                cropCanvas.width = Math.max(1, Math.round(longSide * aspectRatio));
            }
            cropCanvas.style.aspectRatio = `${targetWidth} / ${targetHeight}`;
            centerX = cropCanvas.width / 2;
            centerY = cropCanvas.height / 2;
        };

        const constrainCrop = () => {
            const width = cropImage.naturalWidth * baseScale * zoom;
            const height = cropImage.naturalHeight * baseScale * zoom;
            centerX = Math.min(width / 2, Math.max(cropCanvas.width - width / 2, centerX));
            centerY = Math.min(height / 2, Math.max(cropCanvas.height - height / 2, centerY));
            if (width <= cropCanvas.width) centerX = cropCanvas.width / 2;
            if (height <= cropCanvas.height) centerY = cropCanvas.height / 2;
        };

        const drawCrop = () => {
            constrainCrop();
            const width = cropImage.naturalWidth * baseScale * zoom;
            const height = cropImage.naturalHeight * baseScale * zoom;
            context.clearRect(0, 0, cropCanvas.width, cropCanvas.height);
            context.drawImage(cropImage, centerX - width / 2, centerY - height / 2, width, height);
        };

        const releaseSource = () => {
            if (sourceUrl) URL.revokeObjectURL(sourceUrl);
            sourceUrl = '';
            cropImage.removeAttribute('src');
        };

        const cancelCrop = () => {
            cropDialog.close();
            imageInput.value = '';
            cropSave.disabled = false;
            releaseSource();
            showImagePreview(previewImageUrl || appearancePanel?.dataset.savedImage);
        };

        imageInput.addEventListener('change', () => {
            const file = imageInput.files?.[0];
            if (!file) return;
            if (!['image/jpeg', 'image/png', 'image/webp', 'image/gif'].includes(file.type)) {
                imageInput.value = '';
                return;
            }
            cropIsGif = file.type === 'image/gif';
            configureCropFrame();
            releaseSource();
            sourceUrl = URL.createObjectURL(file);
            cropSave.disabled = true;
            if (cropStatus) {
                cropStatus.textContent = 'Loading preview...';
                cropStatus.hidden = false;
            }
            if (!cropDialog.open) cropDialog.showModal();
            cropImage.onload = () => {
                baseScale = Math.max(cropCanvas.width / cropImage.naturalWidth, cropCanvas.height / cropImage.naturalHeight);
                zoom = 1;
                cropZoomInput.value = '1';
                centerX = cropCanvas.width / 2;
                centerY = cropCanvas.height / 2;
                drawCrop();
                if (cropStatus) cropStatus.hidden = true;
                cropSave.disabled = false;
            };
            cropImage.onerror = () => {
                if (cropStatus) cropStatus.textContent = 'This image could not be opened. Choose a JPG, PNG, WebP, or GIF image.';
            };
            cropImage.src = sourceUrl;
        });

        cropZoomInput.addEventListener('input', () => {
            zoom = Number(cropZoomInput.value);
            drawCrop();
        });

        cropCanvas.addEventListener('wheel', (event) => {
            event.preventDefault();
            const bounds = cropCanvas.getBoundingClientRect();
            const scale = cropCanvas.width / bounds.width;
            const cursorX = (event.clientX - bounds.left) * scale;
            const cursorY = (event.clientY - bounds.top) * scale;
            const previousZoom = zoom;
            const nextZoom = Math.min(3, Math.max(1, zoom + (event.deltaY < 0 ? 0.1 : -0.1)));
            if (nextZoom === previousZoom) return;
            const ratio = nextZoom / previousZoom;
            centerX = cursorX - (cursorX - centerX) * ratio;
            centerY = cursorY - (cursorY - centerY) * ratio;
            zoom = nextZoom;
            cropZoomInput.value = String(zoom);
            drawCrop();
        }, { passive: false });

        cropCanvas.addEventListener('pointerdown', (event) => {
            pointer = { x: event.clientX, y: event.clientY, centerX, centerY };
            cropCanvas.setPointerCapture(event.pointerId);
        });
        cropCanvas.addEventListener('pointermove', (event) => {
            if (!pointer) return;
            const scale = cropCanvas.width / cropCanvas.getBoundingClientRect().width;
            centerX = pointer.centerX + (event.clientX - pointer.x) * scale;
            centerY = pointer.centerY + (event.clientY - pointer.y) * scale;
            drawCrop();
        });
        cropCanvas.addEventListener('pointerup', () => { pointer = null; });
        cropCanvas.addEventListener('pointercancel', () => { pointer = null; });
        cropCancelButtons.forEach((button) => button.addEventListener('click', cancelCrop));
        cropDialog.addEventListener('cancel', (event) => {
            event.preventDefault();
            cancelCrop();
        });
        cropDialog.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter' || cropSave.disabled) return;
            event.preventDefault();
            cropSave.click();
        });
        cropSave.addEventListener('click', () => {
            cropSave.disabled = true;
            if (cropIsGif) {
                const width = cropImage.naturalWidth * baseScale * zoom;
                const height = cropImage.naturalHeight * baseScale * zoom;
                const positionX = Math.min(100, Math.max(0, ((cropCanvas.width / 2 - (centerX - width / 2)) / width) * 100));
                const positionY = Math.min(100, Math.max(0, ((cropCanvas.height / 2 - (centerY - height / 2)) / height) * 100));
                if (positionXInput) positionXInput.value = positionX.toFixed(2);
                if (positionYInput) positionYInput.value = positionY.toFixed(2);
                if (imageZoomValue) imageZoomValue.value = zoom.toFixed(2);
                if (previewImageUrl) URL.revokeObjectURL(previewImageUrl);
                previewImageUrl = URL.createObjectURL(imageInput.files[0]);
                showImagePreview(previewImageUrl);
                cropDialog.close();
                releaseSource();
                cropSave.disabled = false;
                return;
            }
            cropCanvas.toBlob((blob) => {
                if (!blob) {
                    cropSave.disabled = false;
                    return;
                }
                const transfer = new DataTransfer();
                transfer.items.add(new File([blob], 'dashboard-background.jpg', { type: 'image/jpeg' }));
                imageInput.files = transfer.files;
                if (positionXInput) positionXInput.value = '50';
                if (positionYInput) positionYInput.value = '50';
                if (imageZoomValue) imageZoomValue.value = '1';
                if (previewImageUrl) URL.revokeObjectURL(previewImageUrl);
                previewImageUrl = URL.createObjectURL(blob);
                showImagePreview(previewImageUrl);
                cropDialog.close();
                releaseSource();
                cropSave.disabled = false;
            }, 'image/jpeg', 0.92);
        });
    }

    const readAppearanceResponse = async (response) => {
        const responseText = await response.text();
        try {
            return JSON.parse(responseText);
        } catch {
            throw new Error(response.ok
                ? 'The background may have saved, but the server returned an invalid response. Refresh once to check it.'
                : `The background could not be saved (server error ${response.status}).`);
        }
    };

    const applySavedAppearance = (data) => {
        appearancePanel.dataset.savedImage = data.imageUrl || '';
        if (backgroundColor) backgroundColor.value = data.backgroundColor;
        if (backgroundValue) backgroundValue.value = data.backgroundColor.toUpperCase();
        if (data.region === 'dashboard_header' && dashboardUserHeader) {
            if (data.backgroundType === 'color') {
                dashboardUserHeader.style.setProperty('--dashboard-user-header-image', 'none');
                dashboardUserHeader.style.setProperty('--dashboard-user-header-color', data.backgroundColor);
                dashboardUserHeader.dataset.userHeaderColor = 'true';
            } else {
                if (data.imageUrl === 'assets/images/y2k-sky-water.png') {
                    dashboardUserHeader.style.removeProperty('--dashboard-user-header-image');
                } else {
                    dashboardUserHeader.style.setProperty('--dashboard-user-header-image', `url("${data.imageUrl}")`);
                }
                dashboardUserHeader.style.removeProperty('--dashboard-user-header-color');
                delete dashboardUserHeader.dataset.userHeaderColor;
            }
        } else if (dashboardBackground) {
            if (data.backgroundColor.toLowerCase() === '#dff2ff') {
                dashboardBackground.style.removeProperty('background-color');
            } else {
                dashboardBackground.style.backgroundColor = data.backgroundColor;
            }
        }
        if (positionXInput) positionXInput.value = String(data.positionX);
        if (positionYInput) positionYInput.value = String(data.positionY);
        if (imageZoomValue) imageZoomValue.value = String(data.zoom);
        const savedFit = imageFits.find((control) => control.value === data.imageFit);
        if (savedFit) savedFit.checked = true;
        if (imageBlur) imageBlur.value = String(data.imageBlur);
        if (imageBlurValue) imageBlurValue.value = `${data.imageBlur}px`;
        if (previewImageUrl) {
            URL.revokeObjectURL(previewImageUrl);
            previewImageUrl = '';
        }
        if (backgroundPreview) backgroundPreview.src = data.imageUrl || '';
        if (imageInput) imageInput.value = '';
        if (data.imageUrl) {
            showImagePreview(data.imageUrl);
        } else {
            if (backgroundSurface) {
                backgroundSurface.hidden = true;
                backgroundSurface.style.backgroundImage = 'none';
                backgroundSurface.style.filter = 'none';
            }
            if (backgroundThumbnail?.tagName === 'IMG') {
                const emptyThumbnail = document.createElement('div');
                emptyThumbnail.className = 'dashboard-background-thumbnail is-empty';
                emptyThumbnail.textContent = 'No image selected';
                emptyThumbnail.dataset.dashboardBackgroundThumbnail = '';
                backgroundThumbnail.replaceWith(emptyThumbnail);
                backgroundThumbnail = emptyThumbnail;
            }
        }
        if (imageRemove) imageRemove.hidden = !data.imageUrl || data.imageUrl === 'assets/images/y2k-sky-water.png';
        const savedMode = backgroundModes.find((control) => control.value === data.backgroundType);
        if (savedMode) savedMode.checked = true;
        setBackgroundMode(data.backgroundType);
    };

    const postAppearanceAction = async (action) => {
        const formData = new FormData(appearanceForm);
        formData.set('action', action);
        formData.set('response_format', 'json');
        formData.delete('background_image');
        const response = await fetch(appearanceForm.getAttribute('action') || window.location.href, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });
        const data = await readAppearanceResponse(response);
        if (!response.ok || !data.ok) throw new Error(data.error || 'The background could not be updated.');
        applySavedAppearance(data);
        if (appearanceStatus) appearanceStatus.textContent = '';
        showToast(data.notice || 'Background updated.');
    };

    imageRemove?.addEventListener('click', async () => {
        imageRemove.disabled = true;
        try {
            await postAppearanceAction('remove_dashboard_background_image');
        } catch (error) {
            if (appearanceStatus) {
                appearanceStatus.textContent = error.message || 'The background image could not be removed.';
                appearanceStatus.classList.add('is-error');
            }
        } finally {
            imageRemove.disabled = false;
        }
    });

    const closeResetDialog = () => resetDialog?.close();
    resetOpen?.addEventListener('click', () => resetDialog?.showModal());
    resetCancelButtons.forEach((button) => button.addEventListener('click', closeResetDialog));
    resetDialog?.addEventListener('cancel', (event) => {
        event.preventDefault();
        closeResetDialog();
    });
    resetConfirm?.addEventListener('click', async () => {
        resetConfirm.disabled = true;
        try {
            await postAppearanceAction('reset_dashboard_background');
            closeResetDialog();
        } catch (error) {
            closeResetDialog();
            if (appearanceStatus) {
                appearanceStatus.textContent = error.message || 'The dashboard settings could not be reset.';
                appearanceStatus.classList.add('is-error');
            }
        } finally {
            resetConfirm.disabled = false;
        }
    });

    copySettings?.addEventListener('click', async () => {
        copySettings.disabled = true;
        if (appearanceStatus) {
            appearanceStatus.textContent = 'Copying settings...';
            appearanceStatus.classList.remove('is-error');
        }
        try {
            await postAppearanceAction('copy_dashboard_background');
        } catch (error) {
            if (appearanceStatus) {
                appearanceStatus.textContent = error.message || 'The appearance settings could not be copied.';
                appearanceStatus.classList.add('is-error');
            }
        } finally {
            copySettings.disabled = false;
        }
    });

    if (appearanceForm && appearancePanel) {
        appearanceForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const submitButton = appearanceForm.querySelector('button[type="submit"]');
            if (submitButton) submitButton.disabled = true;
            if (appearanceStatus) {
                appearanceStatus.textContent = 'Saving...';
                appearanceStatus.classList.remove('is-error');
            }

            try {
                const formData = new FormData(appearanceForm);
                formData.set('response_format', 'json');
                const response = await fetch(appearanceForm.getAttribute('action') || window.location.href, {
                    method: 'POST',
                    body: formData,
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                });
                const data = await readAppearanceResponse(response);
                if (!response.ok || !data.ok) throw new Error(data.error || 'The background could not be saved.');
                applySavedAppearance(data);
                if (appearanceStatus) appearanceStatus.textContent = '';
                showToast('Background saved.');
            } catch (error) {
                if (appearanceStatus) {
                    appearanceStatus.textContent = error.message || 'The background could not be saved.';
                    appearanceStatus.classList.add('is-error');
                }
            } finally {
                if (submitButton) submitButton.disabled = false;
            }
        });
    }

});
