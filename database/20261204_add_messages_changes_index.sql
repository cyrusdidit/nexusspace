ALTER TABLE messages
    ADD KEY messages_changes (sender_id, receiver_id, updated_at);
