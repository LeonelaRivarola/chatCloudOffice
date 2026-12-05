-- Vista del panel del cliente (Gestion Real) por departamento:
--   full = completa | billing = administracion (saldo, facturas, links de pago) | support = soporte (contratos, domicilios, conexiones)
-- Admin y supervisores ven la completa y pueden cambiar de vista desde el panel.
ALTER TABLE departments ADD COLUMN panel_view VARCHAR(16) NOT NULL DEFAULT 'full' COMMENT 'full / billing / support';

-- Asignacion inicial por nombre (se puede cambiar en Administracion > Departamentos)
UPDATE departments SET panel_view = 'support' WHERE panel_view = 'full' AND (name LIKE '%soporte%' OR name LIKE '%tecnic%' OR name LIKE '%técnic%');
UPDATE departments SET panel_view = 'billing' WHERE panel_view = 'full' AND (name LIKE '%administra%' OR name LIKE '%cobranza%' OR name LIKE '%factura%');
