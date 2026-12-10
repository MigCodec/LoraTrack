# LoraTrack Customer Documentation

This directory contains the official customer-facing documentation for deploying, operating, integrating, administering, and using LoraTrack.

## Intended Audience

- Customer project sponsors and service owners.
- Business and operational users.
- Organization administrators.
- Infrastructure and database administrators.
- Cybersecurity, architecture, and integration teams.
- Support and field commissioning personnel.

## Published Documents

- [Customer Technical and User Guide](LoraTrack-Technical-Documentation.pdf): product scope, user procedures, integrations, security model, field commissioning, and operational responsibilities.
- [Production Infrastructure and Operations Guide](LoraTrack-Deployment-Guide.pdf): production requirements, installation, configuration, scheduler operation, security hardening, monitoring, backup, recovery, and validation.
- [User Guide](user-guide.md): role-based application usage and administrative procedures.

The current publication version is recorded in [`VERSION`](VERSION). Stable HTML and Markdown editions are provided alongside each PDF for accessibility and controlled distribution.

## Customer Implementation Documents

- [Executive Product and Technical Summary](engineering/executive-technical-summary.md)
- [System Architecture](architecture/system-architecture.md)
- [Production Deployment Architecture](architecture/production-deployment.md)
- [External Integrations](engineering/integrations.md)
- [API Contracts](engineering/api-contracts.md) and [Swagger UI for location exports](https://v1.loratrack.cl/docs/api), available at `/docs/api` on each deployment.
- [Security and Identity](engineering/security-and-identity.md)
- [Production Infrastructure Requirements](operations/dependency-matrix.md)
- [Production Deployment and Configuration](operations/deployment-and-environments.md)
- [Ubuntu LTS Deployment](operations/deployment-ubuntu-lts.md)
- [Windows Server and IIS Deployment](operations/deployment-windows-iis.md)
- [Operations Runbook](operations/operations-runbook.md)
- [Field Commissioning](operations/field-commissioning.md)
- [TTI Integration](integrations/tti.md)
- [SAP Integration](integrations/sap.md)

## Use and Assurance

Infrastructure sizing, availability objectives, retention periods, and recovery objectives must be approved for each production environment. References to security standards describe recommended alignment and do not constitute certification, customer acceptance, or an independent audit.
