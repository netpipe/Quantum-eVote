// ChartView: the pan / zoom / hover chart view from your CoinGecko app (main.cpp), unchanged except
// that it reports when the user moves the view (so the 5-second refresh keeps their zoom).
#pragma once
#include <QtCharts/QChartView>
#include <QtCharts/QChart>
#include <QMouseEvent>
#include <QWheelEvent>
#include <QGraphicsView>

QT_CHARTS_USE_NAMESPACE

class ChartView : public QChartView
{
    Q_OBJECT

public:
    explicit ChartView(QChart *chart, QWidget *parent = nullptr)
        : QChartView(chart, parent)
    {
        setMouseTracking(true);
        setDragMode(QGraphicsView::NoDrag);
        setRenderHint(QPainter::Antialiasing);
    }

signals:
    void hoverMoved(const QPointF &valuePos, const QPoint &globalPos);
    void resetZoomRequested();
    void viewMovedByUser();

protected:
    void mousePressEvent(QMouseEvent *event) override
    {
        if (event->button() == Qt::LeftButton) {
            m_panning = true;
            m_lastMousePos = event->pos();
            setCursor(Qt::ClosedHandCursor);
            event->accept();
            return;
        }
        QChartView::mousePressEvent(event);
    }

    void mouseMoveEvent(QMouseEvent *event) override
    {
        if (m_panning && (event->buttons() & Qt::LeftButton)) {
            const QPoint delta = event->pos() - m_lastMousePos;
            if (chart()) {
                chart()->scroll(-delta.x(), delta.y());
                emit viewMovedByUser();
            }
            m_lastMousePos = event->pos();
            event->accept();
            return;
        }

        if (chart() && !chart()->axes().isEmpty()) {
            const QPointF scenePos = mapToScene(event->pos());
            if (chart()->plotArea().contains(scenePos)) {
                const QPointF valuePos = chart()->mapToValue(scenePos);
                emit hoverMoved(valuePos, mapToGlobal(event->pos()));
            }
        }
        QChartView::mouseMoveEvent(event);
    }

    void mouseReleaseEvent(QMouseEvent *event) override
    {
        if (event->button() == Qt::LeftButton) {
            m_panning = false;
            setCursor(Qt::ArrowCursor);
            event->accept();
            return;
        }
        QChartView::mouseReleaseEvent(event);
    }

    void mouseDoubleClickEvent(QMouseEvent *event) override
    {
        Q_UNUSED(event)
        emit resetZoomRequested();
    }

    void wheelEvent(QWheelEvent *event) override
    {
        if (!chart()) { event->ignore(); return; }
        chart()->zoom(event->angleDelta().y() > 0 ? 1.15 : 1.0 / 1.15);
        emit viewMovedByUser();
        event->accept();
    }

private:
    bool m_panning = false;
    QPoint m_lastMousePos;
};
