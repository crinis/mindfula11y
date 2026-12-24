CREATE TABLE tt_content (
	# Explicit definitions: the heading-type selects carry an itemsProcFunc, so
	# schema auto-generation falls back to a nullable TEXT column for these
	# short values. Deliberately nullable: a NOT NULL conversion would fail the
	# ALTER on strict-mode MySQL/MariaDB wherever existing rows hold NULL.
	tx_mindfula11y_headingtype varchar(10) DEFAULT NULL,
	tx_mindfula11y_childheadingtype varchar(10) DEFAULT NULL
);

CREATE TABLE pages (
	# The scan endpoints find a scan's page by its id on every status request.
	# Prefix length as on core's slug index: a full utf8mb4 varchar(255) key
	# exceeds the limit of tables still in an older InnoDB row format.
	KEY tx_mindfula11y_scanid (tx_mindfula11y_scanid(64))
);
