# cxcore

A PHP-based commissioning management and monitoring application designed to organize, track, and oversee commissioning activities across projects. Inspired by platforms such as CXAlloy and CXTool.

## Overview

cxcore provides a centralized workspace for managing commissioning projects, tracking system progress, documenting issues, and monitoring commissioning activities from initial verification to project completion.

## Core Features

- **Project Management** — Organize projects, buildings, systems, and equipment.
- **Commissioning Tracking** — Monitor commissioning activities, checklists, and test progress.
- **Issue Management** — Record, assign, track, and resolve deficiencies.
- **Documentation** — Centralize commissioning records, reports, and attachments.
- **User Management** — Manage users, roles, and project access.
- **Progress Monitoring** — Track completion status and commissioning milestones.
- **Role-Based Access Control** — Restrict access based on assigned roles and permissions.

## Technology Requirements

- PHP
- MySQL/MariaDB
- Apache or Nginx
- HTML, CSS, and JavaScript

## Installation

1. Clone the repository:

   ```bash
   git clone https://github.com/cliffamadeus/cxcore.git
   cd cxcore
   ```

2. Configure database credentials in `config/`.

3. Apply database migrations from `database/`.

4. Start the development server:

   ```bash
   php -S localhost:8000
   ```

5. Open `http://localhost:8000` in your browser.

## Usage

1. Log in to the application.
2. Create or access a commissioning project.
3. Organize systems and equipment.
4. Record commissioning activities and test results.
5. Track deficiencies and corrective actions.
6. Monitor project progress and completion.

## Author

**cliffamadeus** — [GitHub Profile](https://github.com/cliffamadeus)
