ALTER TABLE aowow_quests
    DROP KEY nextQuestIdChain,
    ADD KEY idx_breadcrumb (`breadcrumbForQuestId`),
    ADD KEY idx_nextQuest (`nextQuestId`),
    ADD KEY idx_prevQuest (`prevQuestId`),
    ADD KEY idx_exclusiveGroup (`exclusiveGroup`),
    ADD KEY idx_nextChain (`nextQuestIdChain`);
